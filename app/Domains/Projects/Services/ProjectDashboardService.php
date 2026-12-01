<?php

namespace App\Domains\Projects\Services;

use App\Domains\Projects\DTO\DashboardKpiDTO;
use App\Domains\Projects\DTO\ReportFilterDTO;
use App\Domains\Projects\Models\Issue;
use App\Domains\Projects\Models\Milestone;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectMember;
use App\Domains\Projects\Models\Task;
use App\Domains\Projects\Models\TimeLog;
use App\Domains\Projects\Repositories\TaskDependencyRepositoryInterface;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProjectDashboardService
{
    public const HEALTH_ON_TRACK = 'on_track';
    public const HEALTH_AT_RISK  = 'at_risk';
    public const HEALTH_CRITICAL = 'critical';

    /** @var array<string, list<int>> */
    private array $projectIdsCache = [];

    /** @var array<string, Collection> */
    private array $activeProjectsCache = [];

    /** @var array<string, array<int, true>> */
    private array $blockedMilestonesCache = [];

    /** @var array<string, array{distribution: array<string, int>, critical_open: int}> */
    private array $issueDistributionCache = [];

    private readonly TaskDependencyRepositoryInterface $dependencies;

    public function __construct(
        private readonly MilestoneService $milestoneService,
        ?TaskDependencyRepositoryInterface $dependencies = null,
    ) {
        $this->dependencies = $dependencies ?? app(TaskDependencyRepositoryInterface::class);
    }

    public function getPortfolioKpis(ReportFilterDTO $filters): DashboardKpiDTO
    {
        $filterKey = $this->filterCacheKey($filters);
        unset($this->activeProjectsCache[$filterKey], $this->blockedMilestonesCache[$filterKey], $this->issueDistributionCache[$filterKey]);

        $projectRows = $this->buildProjectQuery($filters)->get(['id', 'status', 'budget_amount', 'budget_hours']);
        $projectIds = $projectRows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->projectIdsCache[$filterKey] = $projectIds;

        $totalProjects = $projectRows->count();
        $activeProjectsCount = $projectRows->where('status', Project::STATUS_ACTIVE)->count();
        $completedProjectsCount = $projectRows->whereIn('status', [Project::STATUS_COMPLETED, Project::STATUS_CLOSED])->count();
        $onHoldProjectsCount = $projectRows->where('status', Project::STATUS_ON_HOLD)->count();

        // Health derivation across active projects (reused by getProjectsHealthList)
        $onTrackCount = 0;
        if ($activeProjectsCount > 0) {
            $activeProjects = $this->getActiveProjects($filters);
            $blockedMilestones = $this->getBlockedMilestoneIds($filters, $projectIds);

            foreach ($activeProjects as $project) {
                $health = $this->resolveProjectHealth($project, $blockedMilestones);
                if ($health['state'] === self::HEALTH_ON_TRACK) {
                    $onTrackCount++;
                }
            }
        } else {
            $this->activeProjectsCache[$filterKey] = new \Illuminate\Database\Eloquent\Collection();
            $this->blockedMilestonesCache[$filterKey] = [];
        }

        $healthScore = $activeProjectsCount > 0
            ? round(($onTrackCount / $activeProjectsCount) * 100, 1)
            : 100.0;

        $totalBudgetAmount = (float) $projectRows->sum(fn ($p) => (float) ($p->budget_amount ?? 0));
        $totalBudgetHours  = (float) $projectRows->sum(fn ($p) => (float) ($p->budget_hours ?? 0));

        if ($projectIds === []) {
            return new DashboardKpiDTO(
                total_projects: 0,
                active_projects: 0,
                completed_projects: 0,
                on_hold_projects: 0,
                portfolio_health_score: 100.0,
                total_budget_amount: 0.0,
                total_incurred_cost: 0.0,
                cost_consumption_percent: null,
                total_budget_hours: 0.0,
                total_tracked_hours: 0.0,
                hours_consumption_percent: null,
                overdue_tasks_count: 0,
                overdue_milestones_count: 0,
                open_issues_count: 0,
                critical_issues_count: 0,
                unbilled_approved_hours: 0.0,
                unbilled_amount: 0.0,
            );
        }

        // Worklogs & Costs (single combined aggregate query)
        $timeLogQuery = TimeLog::query()
            ->where('tenant_id', $filters->tenant_id)
            ->whereIn('project_id', $projectIds);

        if ($filters->company_id) {
            $timeLogQuery->where('company_id', $filters->company_id);
        }
        if ($filters->start_date && $filters->end_date) {
            $timeLogQuery->whereBetween('log_date', [$filters->start_date->toDateString(), $filters->end_date->toDateString()]);
        }

        $timeStats = $timeLogQuery->selectRaw('
            COALESCE(SUM(hours), 0) as total_hours,
            COALESCE(SUM(hours * COALESCE(hourly_rate, 0)), 0) as total_cost,
            COALESCE(SUM(CASE WHEN is_billable = 1 AND approval_status = ? AND is_invoiced = 0 THEN hours ELSE 0 END), 0) as unbilled_hours,
            COALESCE(SUM(CASE WHEN is_billable = 1 AND approval_status = ? AND is_invoiced = 0 THEN hours * COALESCE(hourly_rate, 0) ELSE 0 END), 0) as unbilled_amount
        ', [TimeLog::STATUS_APPROVED, TimeLog::STATUS_APPROVED])->first();

        $totalTrackedHours = (float) ($timeStats->total_hours ?? 0.0);
        $timesheetCost = (float) ($timeStats->total_cost ?? 0.0);
        $unbilledApprovedHours = (float) ($timeStats->unbilled_hours ?? 0.0);
        $unbilledAmount = (float) ($timeStats->unbilled_amount ?? 0.0);

        $productionOrders = \App\Domains\Production\Models\ProductionOrder::query()
            ->where('tenant_id', $filters->tenant_id)
            ->where(function ($q) use ($projectIds) {
                $q->whereIn('project_id', $projectIds)
                  ->orWhereHas('projectTask', function ($tq) use ($projectIds) {
                      $tq->whereIn('project_id', $projectIds);
                  });
            })
            ->with([
                'reservations.product',
                'issues.product',
                'operations.routingOperation',
                'operations.workCenter',
            ])
            ->get();

        $productionCost = 0.0;
        if ($productionOrders->isNotEmpty()) {
            $varianceService = app(\App\Domains\Production\Services\ProductionCostVarianceService::class);
            $adjustmentService = app(\App\Domains\Production\Services\ProductionCostAdjustmentService::class);

            foreach ($productionOrders as $order) {
                $analysis = $varianceService->getCostAnalysis($order);
                $finalSummary = $adjustmentService->getFinalCostingSummary($order, $analysis);
                $productionCost += (float) ($finalSummary['totals']['final'] ?? 0.0);
            }
        }

        $totalIncurredCost = $timesheetCost + $productionCost;

        $costConsumptionPercent = $totalBudgetAmount > 0
            ? round(($totalIncurredCost / $totalBudgetAmount) * 100, 1)
            : null;

        $hoursConsumptionPercent = $totalBudgetHours > 0
            ? round(($totalTrackedHours / $totalBudgetHours) * 100, 1)
            : null;

        // Overdue tasks
        $today = Carbon::today()->toDateString();
        $overdueTasksCount = Task::query()
            ->where('tenant_id', $filters->tenant_id)
            ->whereIn('project_id', $projectIds)
            ->where('due_date', '<', $today)
            ->whereNotIn('status', [Task::STATUS_COMPLETED, Task::STATUS_CANCELLED])
            ->count();

        // Overdue milestones
        $overdueMilestonesCount = Milestone::query()
            ->where('tenant_id', $filters->tenant_id)
            ->whereIn('project_id', $projectIds)
            ->where('due_date', '<', $today)
            ->whereNotIn('status', [Milestone::STATUS_COMPLETED, Milestone::STATUS_CLOSED])
            ->count();

        // Issues (reuses grouped distribution query so project_issues is only scanned once)
        $issueSummary = $this->loadIssueDistributionSummary($filters);
        $openIssuesCount = $issueSummary['distribution']['open'];
        $criticalIssuesCount = $issueSummary['critical_open'];

        return new DashboardKpiDTO(
            total_projects: $totalProjects,
            active_projects: $activeProjectsCount,
            completed_projects: $completedProjectsCount,
            on_hold_projects: $onHoldProjectsCount,
            portfolio_health_score: $healthScore,
            total_budget_amount: $totalBudgetAmount,
            total_incurred_cost: $totalIncurredCost,
            cost_consumption_percent: $costConsumptionPercent,
            total_budget_hours: $totalBudgetHours,
            total_tracked_hours: $totalTrackedHours,
            hours_consumption_percent: $hoursConsumptionPercent,
            overdue_tasks_count: $overdueTasksCount,
            overdue_milestones_count: $overdueMilestonesCount,
            open_issues_count: $openIssuesCount,
            critical_issues_count: $criticalIssuesCount,
            unbilled_approved_hours: $unbilledApprovedHours,
            unbilled_amount: $unbilledAmount,
        );
    }

    /**
     * @param array<int, true>|null $blockedMilestoneIds
     */
    public function resolveProjectHealth(Project $project, ?array $blockedMilestoneIds = null): array
    {
        if ($project->status !== Project::STATUS_ACTIVE) {
            return ['state' => 'not_applicable', 'reason' => null];
        }

        $today = Carbon::today();
        $milestones = $project->milestones ?? collect();
        $tasks = $project->tasks ?? collect();
        $issues = $project->issues ?? collect();

        // 1. Critical Check: Overdue milestones
        $overdueMilestone = $milestones->first(fn ($m) =>
            $m->due_date && $m->due_date->lt($today) && !in_array($m->status, [Milestone::STATUS_COMPLETED, Milestone::STATUS_CLOSED], true)
        );
        if ($overdueMilestone) {
            return ['state' => self::HEALTH_CRITICAL, 'reason' => 'Milestone overdue: ' . $overdueMilestone->name];
        }

        // 1. Critical Check: Overdue tasks
        $overdueTask = $tasks->first(fn ($t) =>
            $t->due_date && Carbon::parse($t->due_date)->lt($today) && !in_array($t->status, [Task::STATUS_COMPLETED, Task::STATUS_CANCELLED], true)
        );
        if ($overdueTask) {
            return ['state' => self::HEALTH_CRITICAL, 'reason' => 'Task overdue: ' . $overdueTask->title];
        }

        // 1. Critical Check: Open Critical issues
        $criticalIssue = $issues->first(fn ($i) =>
            $i->severity === 'Critical' && !in_array($i->status, [Issue::STATUS_RESOLVED, Issue::STATUS_CLOSED], true)
        );
        if ($criticalIssue) {
            return ['state' => self::HEALTH_CRITICAL, 'reason' => 'Open critical defect: ' . $criticalIssue->issue_number];
        }

        // 1. Critical Check: Severe budget overrun (> 110%)
        $budgetHours = (float) ($project->budget_hours ?? 0);
        $actualHours = (float) $tasks->sum(fn ($t) => (float) $t->actual_hours);
        if ($budgetHours > 0 && $actualHours > ($budgetHours * 1.10)) {
            $overrun = round((($actualHours - $budgetHours) / $budgetHours) * 100);
            return ['state' => self::HEALTH_CRITICAL, 'reason' => "Hours overrun by {$overrun}%"];
        }

        // 2. At Risk Check: Milestones behind pace
        foreach ($milestones as $milestone) {
            $hasOpenDeps = $blockedMilestoneIds !== null
                ? isset($blockedMilestoneIds[$milestone->id])
                : null;
            $mHealth = $this->milestoneService->resolveHealth($milestone, $hasOpenDeps);
            if ($mHealth['state'] === MilestoneService::HEALTH_AT_RISK || $mHealth['state'] === MilestoneService::HEALTH_BLOCKED) {
                return ['state' => self::HEALTH_AT_RISK, 'reason' => 'Milestone at risk: ' . $milestone->name];
            }
        }

        // 2. At Risk Check: Open High issues
        $highIssue = $issues->first(fn ($i) =>
            $i->severity === 'High' && !in_array($i->status, [Issue::STATUS_RESOLVED, Issue::STATUS_CLOSED], true)
        );
        if ($highIssue) {
            return ['state' => self::HEALTH_AT_RISK, 'reason' => 'Open high defect: ' . $highIssue->issue_number];
        }

        // 2. At Risk Check: Near budget limit (90% - 110%)
        if ($budgetHours > 0 && $actualHours >= ($budgetHours * 0.90)) {
            $pct = round(($actualHours / $budgetHours) * 100);
            return ['state' => self::HEALTH_AT_RISK, 'reason' => "Approaching budget limit ({$pct}%)"];
        }

        return ['state' => self::HEALTH_ON_TRACK, 'reason' => null];
    }

    public function getProjectsHealthList(ReportFilterDTO $filters, int $limit = 10): Collection
    {
        $projects = $this->getActiveProjects($filters)->take($limit)->values();
        $blockedMilestones = $this->getBlockedMilestoneIds($filters, $this->resolveProjectIds($filters));

        return $projects->map(function (Project $project) use ($blockedMilestones) {
            $health = $this->resolveProjectHealth($project, $blockedMilestones);

            $tasks = $project->tasks ?? collect();
            $eligibleTasks = $tasks->where('status', '!=', Task::STATUS_CANCELLED);
            $completedTasks = $eligibleTasks->where('status', Task::STATUS_COMPLETED);

            $progress = $eligibleTasks->count() > 0
                ? (int) round(($completedTasks->count() / $eligibleTasks->count()) * 100)
                : 0;

            $budgetHours = (float) ($project->budget_hours ?? 0);
            $actualHours = (float) $tasks->sum(fn ($t) => (float) $t->actual_hours);

            return [
                'id'             => $project->id,
                'project_code'   => $project->project_code,
                'name'           => $project->name,
                'client_name'    => $project->customer?->name ?? '—',
                'owner_name'     => $project->owner?->name ?? '—',
                'health_state'   => $health['state'],
                'health_reason'  => $health['reason'],
                'progress'       => $progress,
                'budget_hours'   => $budgetHours,
                'actual_hours'   => $actualHours,
                'hours_percent'  => $budgetHours > 0 ? (int) round(($actualHours / $budgetHours) * 100) : null,
                'open_issues'    => $project->issues->whereNotIn('status', [Issue::STATUS_RESOLVED, Issue::STATUS_CLOSED])->count(),
            ];
        });
    }

    public function getResourceWorkload(ReportFilterDTO $filters, int $limit = 8): Collection
    {
        $projectIds = $this->resolveProjectIds($filters);
        if ($projectIds === []) {
            return collect();
        }

        // Get members active on these projects with user names/emails in a single query
        $memberTable = (new ProjectMember())->getTable();
        $members = ProjectMember::query()
            ->join('users', 'users.id', '=', "{$memberTable}.user_id")
            ->where("{$memberTable}.tenant_id", $filters->tenant_id)
            ->whereIn("{$memberTable}.project_id", $projectIds)
            ->where("{$memberTable}.is_active", true)
            ->get([
                "{$memberTable}.user_id",
                "{$memberTable}.project_id",
                "{$memberTable}.budget_hours",
                'users.name as user_name',
                'users.email as user_email',
            ])
            ->groupBy('user_id');

        if ($members->isEmpty()) {
            return collect();
        }

        $userIds = $members->keys()->map(fn ($id) => (int) $id)->all();

        // Batch open task counts and logged hours across all members in 2 grouped queries (no N+1)
        $openTasksByUserProject = [];
        $openTaskRows = Task::query()
            ->where('tenant_id', $filters->tenant_id)
            ->whereIn('project_id', $projectIds)
            ->whereIn('assignee_id', $userIds)
            ->whereNotIn('status', [Task::STATUS_COMPLETED, Task::STATUS_CANCELLED])
            ->select('assignee_id', 'project_id', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('assignee_id', 'project_id')
            ->get();

        foreach ($openTaskRows as $row) {
            $openTasksByUserProject[(int) $row->assignee_id][(int) $row->project_id] = (int) $row->aggregate;
        }

        $loggedHoursByUserProject = [];
        $timeLogQuery = TimeLog::query()
            ->where('tenant_id', $filters->tenant_id)
            ->whereIn('user_id', $userIds)
            ->whereIn('project_id', $projectIds);

        if ($filters->start_date && $filters->end_date) {
            $timeLogQuery->whereBetween('log_date', [$filters->start_date->toDateString(), $filters->end_date->toDateString()]);
        }

        $loggedHourRows = $timeLogQuery
            ->select('user_id', 'project_id', DB::raw('SUM(hours) as total_hours'))
            ->groupBy('user_id', 'project_id')
            ->get();

        foreach ($loggedHourRows as $row) {
            $loggedHoursByUserProject[(int) $row->user_id][(int) $row->project_id] = (float) $row->total_hours;
        }

        $userWorkload = collect();

        foreach ($members as $userId => $memberAssignments) {
            $firstMember = $memberAssignments->first();
            if (!$firstMember || !$firstMember->user_name) {
                continue;
            }

            $uid = (int) $userId;
            $assignedProjectIds = $memberAssignments->pluck('project_id')->map(fn ($id) => (int) $id)->all();
            $totalBudgetHours = (float) $memberAssignments->sum(fn ($m) => (float) $m->budget_hours);

            $openTasksCount = 0;
            $loggedHours = 0.0;
            foreach ($assignedProjectIds as $pid) {
                $openTasksCount += $openTasksByUserProject[$uid][$pid] ?? 0;
                $loggedHours += $loggedHoursByUserProject[$uid][$pid] ?? 0.0;
            }

            $burnPercent = $totalBudgetHours > 0
                ? (int) round(($loggedHours / $totalBudgetHours) * 100)
                : null;

            $userWorkload->push([
                'user_id'          => $userId,
                'user_name'        => $firstMember->user_name,
                'user_email'       => $firstMember->user_email,
                'project_count'    => count($assignedProjectIds),
                'open_tasks'       => $openTasksCount,
                'budget_hours'     => $totalBudgetHours,
                'logged_hours'     => $loggedHours,
                'burn_percent'     => $burnPercent,
            ]);
        }

        return $userWorkload->sortByDesc('open_tasks')->take($limit)->values();
    }

    public function getUpcomingMilestones(ReportFilterDTO $filters, int $limit = 5): Collection
    {
        $projectIds = $this->resolveProjectIds($filters);
        if ($projectIds === []) {
            return collect();
        }

        return Milestone::query()
            ->where('tenant_id', $filters->tenant_id)
            ->whereIn('project_id', $projectIds)
            ->whereNotIn('status', [Milestone::STATUS_COMPLETED, Milestone::STATUS_CLOSED])
            ->whereNotNull('due_date')
            ->with('project')
            ->orderBy('due_date')
            ->limit($limit)
            ->get();
    }

    public function getIssueSeverityDistribution(ReportFilterDTO $filters): array
    {
        return $this->loadIssueDistributionSummary($filters)['distribution'];
    }

    /**
     * @return array{distribution: array<string, int>, critical_open: int}
     */
    private function loadIssueDistributionSummary(ReportFilterDTO $filters): array
    {
        $filterKey = $this->filterCacheKey($filters);
        if (isset($this->issueDistributionCache[$filterKey])) {
            return $this->issueDistributionCache[$filterKey];
        }

        $projectIds = $this->resolveProjectIds($filters);
        if ($projectIds === []) {
            return $this->issueDistributionCache[$filterKey] = [
                'distribution' => [
                    'critical' => 0,
                    'high'     => 0,
                    'medium'   => 0,
                    'low'      => 0,
                    'open'     => 0,
                    'resolved' => 0,
                    'total'    => 0,
                ],
                'critical_open' => 0,
            ];
        }

        $rows = Issue::query()
            ->where('tenant_id', $filters->tenant_id)
            ->whereIn('project_id', $projectIds)
            ->selectRaw(
                'severity, COUNT(*) as total_count, '
                . 'SUM(CASE WHEN status NOT IN (?, ?) THEN 1 ELSE 0 END) as open_count, '
                . 'SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as resolved_count',
                [Issue::STATUS_RESOLVED, Issue::STATUS_CLOSED, Issue::STATUS_RESOLVED, Issue::STATUS_CLOSED]
            )
            ->groupBy('severity')
            ->get();

        $counts = [];
        $openCount = 0;
        $resolvedCount = 0;
        $criticalOpen = 0;

        foreach ($rows as $row) {
            $counts[$row->severity] = (int) $row->total_count;
            $openCount += (int) $row->open_count;
            $resolvedCount += (int) $row->resolved_count;
            if ($row->severity === 'Critical') {
                $criticalOpen = (int) $row->open_count;
            }
        }

        return $this->issueDistributionCache[$filterKey] = [
            'distribution' => [
                'critical' => (int) ($counts['Critical'] ?? 0),
                'high'     => (int) ($counts['High'] ?? 0),
                'medium'   => (int) ($counts['Medium'] ?? 0),
                'low'      => (int) ($counts['Low'] ?? 0),
                'open'     => $openCount,
                'resolved' => $resolvedCount,
                'total'    => array_sum($counts),
            ],
            'critical_open' => $criticalOpen,
        ];
    }

    /**
     * @return list<int>
     */
    private function resolveProjectIds(ReportFilterDTO $filters): array
    {
        $key = $this->filterCacheKey($filters);

        return $this->projectIdsCache[$key] ??= $this->buildProjectQuery($filters)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function getActiveProjects(ReportFilterDTO $filters): Collection
    {
        $key = $this->filterCacheKey($filters);

        return $this->activeProjectsCache[$key] ??= $this->buildProjectQuery($filters)
            ->where('status', Project::STATUS_ACTIVE)
            ->with(['customer', 'owner', 'milestones', 'tasks', 'issues'])
            ->get();
    }

    /**
     * @param list<int> $projectIds
     * @return array<int, true>
     */
    private function getBlockedMilestoneIds(ReportFilterDTO $filters, array $projectIds): array
    {
        $key = $this->filterCacheKey($filters);

        return $this->blockedMilestonesCache[$key] ??= $this->dependencies->blockedMilestoneIdsForProjects($projectIds);
    }

    private function filterCacheKey(ReportFilterDTO $filters): string
    {
        return md5(json_encode([
            $filters->tenant_id,
            $filters->company_id,
            $filters->branch_id,
            $filters->project_id,
            $filters->customer_id,
            $filters->status,
            $filters->priority,
            $filters->user_id,
            $filters->start_date?->toDateString(),
            $filters->end_date?->toDateString(),
            $filters->search,
        ]));
    }

    public function buildProjectQuery(ReportFilterDTO $filters): Builder
    {
        $query = Project::query()->where('tenant_id', $filters->tenant_id);

        if ($filters->company_id) {
            $query->where('company_id', $filters->company_id);
        }
        if ($filters->branch_id) {
            $query->where('branch_id', $filters->branch_id);
        }
        if ($filters->project_id) {
            $query->where('id', $filters->project_id);
        }
        if ($filters->customer_id) {
            $query->where('customer_id', $filters->customer_id);
        }
        if ($filters->status) {
            $query->where('status', $filters->status);
        }
        if ($filters->priority) {
            $query->where('priority', $filters->priority);
        }
        if ($filters->user_id) {
            $userId = $filters->user_id;
            $query->where(function ($q) use ($userId) {
                $q->where('owner_id', $userId)
                  ->orWhere('manager_id', $userId)
                  ->orWhereHas('members', fn ($m) => $m->where('user_id', $userId)->where('is_active', true));
            });
        }
        if ($filters->start_date && $filters->end_date) {
            $query->where(function ($q) use ($filters) {
                $q->whereBetween('start_date', [$filters->start_date->toDateString(), $filters->end_date->toDateString()])
                  ->orWhereBetween('created_at', [$filters->start_date, $filters->end_date]);
            });
        }
        if ($filters->search) {
            $search = $filters->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('project_code', 'like', "%{$search}%");
            });
        }

        return $query;
    }
}
