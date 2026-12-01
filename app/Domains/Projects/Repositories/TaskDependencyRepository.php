<?php

namespace App\Domains\Projects\Repositories;

use App\Domains\Projects\Models\Task;
use App\Domains\Projects\Models\TaskDependency;
use Illuminate\Database\Eloquent\Collection;

class TaskDependencyRepository implements TaskDependencyRepositoryInterface
{
    public function getForTask(int $taskId): Collection
    {
        return TaskDependency::query()
            ->with(['dependsOn'])
            ->where('task_id', $taskId)
            ->orderBy('id')
            ->get();
    }

    public function find(int $id): ?TaskDependency
    {
        return TaskDependency::query()->with(['task', 'dependsOn'])->find($id);
    }

    public function create(array $data): TaskDependency
    {
        return TaskDependency::create($data);
    }

    public function delete(int $id): bool
    {
        $dependency = TaskDependency::findOrFail($id);

        return $dependency->delete();
    }

    public function allEdgesForProject(int $projectId, bool $lockForUpdate = false): Collection
    {
        return TaskDependency::query()
            ->where('project_id', $projectId)
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'task_id', 'depends_on_task_id', 'dependency_type', 'lag_days']);
    }

    public function hasOpenDependenciesForMilestone(int $milestoneId): bool
    {
        return TaskDependency::query()
            ->whereHas('task', function ($query) use ($milestoneId) {
                $query->where('milestone_id', $milestoneId);
            })
            ->whereHas('dependsOn', function ($query) {
                $query->where('status', '!=', Task::STATUS_COMPLETED);
            })
            ->exists();
    }

    public function blockedMilestoneIdsForProjects(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        return TaskDependency::query()
            ->whereIn('project_id', $projectIds)
            ->whereHas('task', fn ($query) => $query->whereNotNull('milestone_id'))
            ->whereHas('dependsOn', fn ($query) => $query->where('status', '!=', Task::STATUS_COMPLETED))
            ->with('task:id,milestone_id')
            ->get(['id', 'task_id'])
            ->pluck('task.milestone_id')
            ->filter()
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }
}
