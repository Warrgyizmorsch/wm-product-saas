<?php

namespace App\Domains\Projects\Services;

use App\Domains\Platform\Services\NotificationRuleService;
use App\Domains\Projects\Events\TaskAssigned;
use App\Domains\Projects\Events\TaskCompleted;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\Task;
use App\Domains\Projects\Models\TaskList;
use App\Domains\Projects\Repositories\TaskRepositoryInterface;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaskService
{
    /**
     * Allowed forward status transitions, per the Functional Flow workflow.
     */
    private const TRANSITIONS = [
        Task::STATUS_OPEN        => [Task::STATUS_IN_PROGRESS, Task::STATUS_ON_HOLD, Task::STATUS_CANCELLED],
        Task::STATUS_IN_PROGRESS => [Task::STATUS_REVIEW, Task::STATUS_ON_HOLD, Task::STATUS_CANCELLED],
        Task::STATUS_REVIEW      => [Task::STATUS_COMPLETED, Task::STATUS_IN_PROGRESS],
        Task::STATUS_ON_HOLD     => [Task::STATUS_IN_PROGRESS],
        Task::STATUS_COMPLETED   => [],
        Task::STATUS_CANCELLED   => [],
    ];

    public function __construct(
        private readonly TaskRepositoryInterface $tasks,
        private readonly ActivityLogService $activity,
        private readonly MilestoneService $milestones,
        private readonly TaskDependencyService $dependencies,
    ) {
    }

    /**
     * Legal next statuses from the given status, per the same TRANSITIONS
     * map enforced in updateStatus() — exposed so the Task Workspace's
     * status control only ever offers choices that won't be rejected.
     *
     * @return array<int, string>
     */
    public function legalTransitions(string $status): array
    {
        return self::TRANSITIONS[$status] ?? [];
    }

    public function list(Project $project, array $filters = []): Collection
    {
        return $this->tasks->getForProject($project->id, $filters);
    }

    public function find(int $id): ?Task
    {
        return $this->tasks->find($id);
    }

    public function getNextTaskCode(Project $project): string
    {
        $prefix = $project->project_code . '-T-';
        $latest = $this->tasks->latestCodeForProject($project->id);

        $nextSeq = $latest ? intval(str_replace($prefix, '', $latest)) + 1 : 1;

        return $prefix . str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
    }

    public function create(Project $project, array $data): Task
    {
        return DB::transaction(function () use ($project, $data) {
            $taskList = TaskList::findOrFail($data['task_list_id']);

            if (isset($data['assigned_to']) && !isset($data['assignee_id'])) {
                $data['assignee_id'] = $data['assigned_to'];
            }

            $data['project_id'] = $project->id;
            $data['tenant_id'] = $project->tenant_id;
            $data['company_id'] = $data['company_id'] ?? $project->company_id;
            $data['branch_id'] = $data['branch_id'] ?? $project->branch_id;
            $data['milestone_id'] = $taskList->milestone_id ?? $data['milestone_id'] ?? null;
            $data['task_code'] = $this->getNextTaskCode($project);
            $data['position'] = $this->nextPosition($taskList);
            $data['status'] = $data['status'] ?? Task::STATUS_OPEN;
            if (array_key_exists('billing_amount', $data) && $data['billing_amount'] !== null && $data['billing_amount'] !== '') {
                $data['billing_amount'] = convert_to_base((float) $data['billing_amount']);
            }

            $task = $this->tasks->create($data);

            if ($task->milestone_id) {
                $this->milestones->recalculateProgress($task->milestone_id);
            }

            $this->activity->record(
                $project,
                'task.created',
                "Task '{$task->title}' created",
                null,
                $task,
            );

            $assigneeId = $task->assignee_id ?? $task->assigned_to ?? $data['assignee_id'] ?? $data['assigned_to'] ?? null;
            if (!empty($assigneeId)) {
                $actor = auth()->user() ?? $project->manager ?? $project->owner ?? User::first();
                if ($actor) {
                    event(new TaskAssigned($task, $actor));

                    try {
                        NotificationRuleService::trigger('projects.task.assigned', [
                            'tenant_id'        => $project->tenant_id,
                            'task_code'        => $task->task_code,
                            'title'            => $task->title,
                            'project'          => $project->name,
                            'actor'            => $actor->name,
                            'assigned_user_id' => $assigneeId,
                            'exclude_user_ids' => [$actor->id],
                        ], $project, $task);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('projects.task.assigned notification failed: ' . $e->getMessage());
                    }
                }
            }

            return $task;
        });
    }

    public function update(Task $task, array $data): Task
    {
        return DB::transaction(function () use ($task, $data) {
            $project = $task->project;
            $oldMilestoneId = $task->milestone_id;
            $oldStatus = $task->status;

            if (array_key_exists('status', $data) && $data['status'] !== $oldStatus) {
                $this->dependencies->assertCanTransition($task, $data['status']);
            }

            if (array_key_exists('task_list_id', $data) && (int) $data['task_list_id'] !== $task->task_list_id) {
                $taskList = TaskList::findOrFail($data['task_list_id']);
                if (!array_key_exists('milestone_id', $data)) {
                    $data['milestone_id'] = $taskList->milestone_id;
                }
                $data['position'] = $this->nextPosition($taskList);
            }

            if (array_key_exists('billing_amount', $data) && $data['billing_amount'] !== null && $data['billing_amount'] !== '') {
                $data['billing_amount'] = convert_to_base((float) $data['billing_amount']);
            }

            $task = $this->tasks->update($task->id, $data);

            if ($task->milestone_id !== $oldMilestoneId) {
                $this->milestones->recalculateProgress($oldMilestoneId);
                $this->milestones->recalculateProgress($task->milestone_id);
            } elseif (array_key_exists('status', $data) && $data['status'] !== $oldStatus && $task->milestone_id) {
                $this->milestones->recalculateProgress($task->milestone_id);
            }

            $this->activity->record(
                $project,
                'task.updated',
                "Task '{$task->title}' updated",
                null,
                $task,
            );

            if (array_key_exists('status', $data) && $data['status'] === Task::STATUS_COMPLETED && $oldStatus !== Task::STATUS_COMPLETED) {
                $actor = auth()->user() ?? $project?->manager ?? User::first();
                if ($actor) {
                    event(new TaskCompleted($task, $actor));

                    try {
                        NotificationRuleService::trigger('projects.task.completed', [
                            'tenant_id'        => $project?->tenant_id ?? $task->tenant_id,
                            'task_code'        => $task->task_code,
                            'title'            => $task->title,
                            'project'          => $project?->name ?? 'Project',
                            'actor'            => $actor->name,
                            'exclude_user_ids' => [$actor->id],
                        ], $project, $task);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('projects.task.completed notification failed: ' . $e->getMessage());
                    }
                }
            }

            return $task;
        });
    }

    /**
     * Update a single field on a task (inline-edit). Kept independent of
     * update()'s task-list/position re-derivation, since none of the fields
     * using this path (title, description, priority, assignee, reviewer,
     * due_date) touch that logic.
     */
    public function updateField(Task $task, string $field, mixed $value): mixed
    {
        return DB::transaction(function () use ($task, $field, $value) {
            $normalizedField = $field === 'assigned_to' ? 'assignee_id' : $field;
            $previousAssigneeId = $task->assignee_id ?? $task->assigned_to;
            $task = $this->tasks->update($task->id, [$normalizedField => $value]);

            $this->activity->record(
                $task->project,
                'task.updated',
                "Task '{$task->title}' updated",
                null,
                $task,
            );

            if (in_array($field, ['assignee_id', 'assigned_to'], true) && !empty($value) && (int) $value !== (int) $previousAssigneeId) {
                $actor = auth()->user() ?? $task->project?->manager ?? User::first();
                if ($actor) {
                    event(new TaskAssigned($task, $actor, $previousAssigneeId));

                    try {
                        NotificationRuleService::trigger('projects.task.assigned', [
                            'tenant_id'        => $task->project?->tenant_id ?? $task->tenant_id,
                            'task_code'        => $task->task_code,
                            'title'            => $task->title,
                            'project'          => $task->project?->name ?? 'Project',
                            'actor'            => $actor->name,
                            'assigned_user_id' => (int) $value,
                            'exclude_user_ids' => [$actor->id],
                        ], $task->project, $task);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('projects.task.assigned notification failed: ' . $e->getMessage());
                    }
                }
            }

            return $task->{$normalizedField};
        });
    }

    /**
     * The single most relevant next step for whoever owns this task, checked
     * in priority order so the Task Workspace ever surfaces at most one
     * state. Expects `dependencies.dependsOn` to already be eager-loaded.
     *
     * @return array{state: string, reason: ?string}|null
     */
    public function deriveNextAction(Task $task): ?array
    {
        if (in_array($task->status, [Task::STATUS_COMPLETED, Task::STATUS_CANCELLED], true)) {
            return null;
        }

        $openDependency = $task->dependencies->first(
            fn ($dependency) => $dependency->dependsOn && $dependency->dependsOn->status !== Task::STATUS_COMPLETED,
        );

        if ($openDependency !== null) {
            return ['state' => 'blocked', 'reason' => $openDependency->dependsOn?->task_code];
        }

        $today = Carbon::today();

        if ($task->due_date !== null && $today->gt($task->due_date)) {
            $daysOverdue = (int) $task->due_date->diffInDays($today);

            return ['state' => 'overdue', 'reason' => (string) $daysOverdue];
        }

        if ($task->due_date !== null && $today->isSameDay($task->due_date)) {
            return ['state' => 'due_today', 'reason' => null];
        }

        if ($task->status === Task::STATUS_REVIEW) {
            return ['state' => 'awaiting_review', 'reason' => $task->reviewer?->name];
        }

        if ($task->status === Task::STATUS_ON_HOLD) {
            return ['state' => 'on_hold', 'reason' => null];
        }

        return null;
    }

    public function updateStatus(Task $task, string $newStatus): Task
    {
        $oldStatus = $task->status;

        if ($newStatus === $oldStatus) {
            return $task;
        }

        if (!in_array($newStatus, self::TRANSITIONS[$oldStatus] ?? [], true)) {
            throw ValidationException::withMessages([
                'status' => "A task cannot move from '{$oldStatus}' to '{$newStatus}'.",
            ]);
        }

        $this->dependencies->assertCanTransition($task, $newStatus);

        return DB::transaction(function () use ($task, $oldStatus, $newStatus) {
            $data = ['status' => $newStatus];
            $data['completed_at'] = $newStatus === Task::STATUS_COMPLETED ? now() : null;

            $updatedTask = $this->tasks->update($task->id, $data);
            $task->status = $newStatus;
            $task->completed_at = $data['completed_at'];

            if ($updatedTask->milestone_id) {
                $this->milestones->recalculateProgress($updatedTask->milestone_id);
            }

            $this->activity->record(
                $updatedTask->project,
                'task.status_changed',
                "Task '{$updatedTask->title}' status changed",
                "Status changed from '{$oldStatus}' to '{$newStatus}'",
                $updatedTask,
                ['old' => $oldStatus, 'new' => $newStatus],
            );

            if ($newStatus === Task::STATUS_COMPLETED) {
                $actor = auth()->user() ?? $updatedTask->project?->manager ?? User::first();
                if ($actor) {
                    event(new TaskCompleted($updatedTask, $actor));

                    try {
                        NotificationRuleService::trigger('projects.task.completed', [
                            'tenant_id'        => $updatedTask->project?->tenant_id ?? $updatedTask->tenant_id,
                            'task_code'        => $updatedTask->task_code,
                            'title'            => $updatedTask->title,
                            'project'          => $updatedTask->project?->name ?? 'Project',
                            'actor'            => $actor->name,
                            'exclude_user_ids' => [$actor->id],
                        ], $updatedTask->project, $updatedTask);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('projects.task.completed notification failed: ' . $e->getMessage());
                    }
                }
            }

            return $updatedTask;
        });
    }

    public function assign(Task $task, array $data): Task
    {
        return DB::transaction(function () use ($task, $data) {
            if (isset($data['assigned_to']) && !isset($data['assignee_id'])) {
                $data['assignee_id'] = $data['assigned_to'];
            }
            $previousAssigneeId = $task->assignee_id ?? $task->assigned_to;

            $task = $this->tasks->update($task->id, $data);

            $this->activity->record(
                $task->project,
                'task.assigned',
                "Task '{$task->title}' assignment updated",
                null,
                $task,
            );

            $newAssigneeId = $task->assignee_id ?? $task->assigned_to ?? $data['assignee_id'] ?? $data['assigned_to'] ?? null;
            if (!empty($newAssigneeId) && (int) $newAssigneeId !== (int) $previousAssigneeId) {
                $actor = auth()->user() ?? $task->project?->manager ?? User::first();
                if ($actor) {
                    event(new TaskAssigned($task, $actor, $previousAssigneeId));

                    try {
                        NotificationRuleService::trigger('projects.task.assigned', [
                            'tenant_id'        => $task->project?->tenant_id ?? $task->tenant_id,
                            'task_code'        => $task->task_code,
                            'title'            => $task->title,
                            'project'          => $task->project?->name ?? 'Project',
                            'actor'            => $actor->name,
                            'assigned_user_id' => (int) $newAssigneeId,
                            'exclude_user_ids' => [$actor->id],
                        ], $task->project, $task);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('projects.task.assigned notification failed: ' . $e->getMessage());
                    }
                }
            }

            return $task;
        });
    }

    public function delete(Task $task): bool
    {
        if ($task->is_invoiced) {
            throw ValidationException::withMessages([
                'task' => 'Cannot delete a task that has already been invoiced.',
            ]);
        }

        return DB::transaction(function () use ($task) {
            $milestoneId = $task->milestone_id;

            $this->activity->record(
                $task->project,
                'task.deleted',
                "Task '{$task->title}' deleted",
                null,
                $task,
            );

            $deleted = $this->tasks->delete($task->id);

            if ($milestoneId) {
                $this->milestones->recalculateProgress($milestoneId);
            }

            return $deleted;
        });
    }

    private function nextPosition(TaskList $taskList): int
    {
        return (int) (Task::query()->where('task_list_id', $taskList->id)->max('position') + 1);
    }
}
