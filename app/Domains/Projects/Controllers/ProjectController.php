<?php

namespace App\Domains\Projects\Controllers;

use App\Domains\CRM\Models\Customer;
use App\Domains\Projects\Exports\ProjectsExport;
use App\Domains\Projects\Models\Issue;
use App\Domains\Projects\Models\Milestone;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\ProjectDocument;
use App\Domains\Projects\Models\ProjectMember;
use App\Domains\Projects\Models\ProjectReview;
use App\Domains\Projects\Models\ChangeRequest;
use App\Domains\Projects\Models\Task;
use App\Domains\Projects\Models\TaskList;
use App\Domains\Projects\Requests\StoreProjectRequest;
use App\Domains\Projects\Requests\UpdateProjectRequest;
use App\Domains\Projects\Services\ActivityLogService;
use App\Domains\Projects\Services\MilestoneService;
use App\Domains\Projects\Services\ProjectMemberService;
use App\Domains\Projects\Services\ProjectService;
use App\Domains\Projects\Services\TaskListService;
use App\Domains\Projects\Services\TaskService;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Services\SalesOrderProjectBridgeService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\InlineEdit\HandlesInlineFieldUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Filter keys shared by the listing and export actions — search, every
 * applied filter, and sort — so export can never observe a different set of
 * projects than what the listing page currently shows.
 */

class ProjectController extends Controller
{
    use HandlesInlineFieldUpdates;

    public function __construct(
        private readonly ProjectService $projects,
        private readonly ActivityLogService $activity,
        private readonly ProjectMemberService $members,
        private readonly MilestoneService $milestones,
        private readonly TaskListService $taskLists,
        private readonly TaskService $tasks,
    ) {
    }

    /**
     * Filter/search/sort keys the listing and export actions both read from
     * the request — kept in one place so the two can never drift apart on
     * which query params they honor.
     */
    private const LIST_FILTER_KEYS = [
        'status',
        'search',
        'sort',
        'direction',
        'priority',
        'client_id',
        'owner_id',
        'start_date',
        'end_date',
    ];

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Project::class);

        $filters = $request->only(self::LIST_FILTER_KEYS);

        $data = [
            'projects' => $this->projects->list($filters),
            'summary' => $this->projects->summary(),
            'statuses' => Project::STATUSES,
            'priorities' => Project::PRIORITIES,
            'filters' => $filters,
            'selectedClient' => $filters['client_id'] ?? null
                ? Customer::query()->find($filters['client_id'], ['id', 'name'])
                : null,
            'selectedOwner' => $filters['owner_id'] ?? null
                ? User::query()->where('tenant_id', require_tenant_id())->find($filters['owner_id'], ['id', 'name'])
                : null,
        ];

        $canCreate = auth()->user()->can('create', Project::class);

        if ($canCreate) {
            $data['nextCode'] = $this->projects->getNextProjectCode();
            $data['confirmedSalesOrders'] = $this->getAvailableConfirmedSalesOrders();
        }

        return view('modules.projects.index', $data);
    }

    /**
     * Get confirmed sales orders available for project conversion within the current tenant and company.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    private function getAvailableConfirmedSalesOrders(): \Illuminate\Database\Eloquent\Collection
    {
        $tenantId = require_tenant_id();
        $companyId = current_company_id();
        $selectedSoId = (int) (old('sales_order_id') ?: request('sales_order_id'));

        $orders = SalesOrder::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'Confirmed')
            ->when($companyId, fn($q) => $q->where(fn($sub) => $sub->whereNull('company_id')->orWhere('company_id', $companyId)))
            ->whereDoesntHave('projects')
            ->with('customer:id,name')
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'sales_order_number', 'customer_id', 'total_amount', 'order_date', 'shipment_date']);

        if ($selectedSoId && !$orders->contains('id', $selectedSoId)) {
            $selectedSo = SalesOrder::query()
                ->where('tenant_id', $tenantId)
                ->where('id', $selectedSoId)
                ->with('customer:id,name')
                ->first(['id', 'sales_order_number', 'customer_id', 'total_amount', 'order_date', 'shipment_date']);

            if ($selectedSo) {
                $orders->prepend($selectedSo);
            }
        }

        return $orders;
    }

    /**
     * Downloads the projects listing filtered/sorted exactly as currently
     * viewed. Reuses the same filter keys and authorization as index(); the
     * query itself comes from ProjectService, which delegates to the
     * repository so no filter logic is duplicated here.
     */
    public function export(Request $request): Response
    {
        $this->authorize('viewAny', Project::class);

        $filters = $request->only(self::LIST_FILTER_KEYS);
        $query = $this->projects->exportQuery($filters);
        $export = new ProjectsExport($query);

        if (strtolower((string) $request->query('format', 'xlsx')) === 'csv') {
            return response()->streamDownload(function () use ($query, $export): void {
                $handle = fopen('php://output', 'w');
                if ($handle === false) {
                    return;
                }

                fputcsv($handle, $export->headings(), ',', '"', '\\');

                $query->chunk(500, function ($chunk) use ($handle, $export): void {
                    foreach ($chunk as $project) {
                        fputcsv($handle, $export->map($project), ',', '"', '\\');
                    }
                    unset($chunk);
                });

                fclose($handle);
            }, ProjectsExport::filename('csv'), [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        return Excel::download($export, ProjectsExport::filename());
    }

    public function searchClients(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Project::class);

        $results = Customer::query()
            ->when($request->filled('q'), fn($q) => $q->where('name', 'like', '%' . $request->query('q') . '%'))
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name']);

        return response()->json([
            'results' => $results->map(fn(Customer $customer) => ['id' => $customer->id, 'text' => $customer->name]),
        ]);
    }

    public function searchOwners(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Project::class);

        $results = User::query()
            ->where('tenant_id', require_tenant_id())
            ->when($request->filled('q'), fn($q) => $q->where('name', 'like', '%' . $request->query('q') . '%'))
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name']);

        return response()->json([
            'results' => $results->map(fn(User $user) => ['id' => $user->id, 'text' => $user->name]),
        ]);
    }

    public function searchTasks(Project $project, Request $request): JsonResponse
    {
        $this->authorize('view', $project);

        $q = trim((string) $request->query('q', ''));

        $results = Task::query()
            ->where('project_id', $project->id)
            ->when($q !== '', function ($query) use ($q): void {
                $query->where(function ($sub) use ($q): void {
                    $sub->where('task_code', 'like', '%' . $q . '%')
                        ->orWhere('title', 'like', '%' . $q . '%');
                });
            })
            ->orderBy('position')
            ->orderBy('id')
            ->limit(25)
            ->get(['id', 'task_code', 'title']);

        return response()->json([
            'results' => $results->map(fn (Task $task) => [
                'id'   => $task->id,
                'text' => $task->task_number . ' - ' . $task->title,
            ]),
        ]);
    }

    public function store(StoreProjectRequest $request, SalesOrderProjectBridgeService $bridgeService): RedirectResponse
    {
        $this->authorize('create', Project::class);

        $validated = $request->validated();

        if (!empty($validated['sales_order_id'])) {
            $order = SalesOrder::query()
                ->where('tenant_id', require_tenant_id())
                ->findOrFail($validated['sales_order_id']);

            if ($order->status !== 'Confirmed') {
                return back()
                    ->withInput()
                    ->withErrors(['sales_order_id' => 'Only Confirmed Sales Orders can be converted to a Delivery Project.']);
            }

            if ($order->projects()->exists()) {
                return back()
                    ->withInput()
                    ->withErrors(['sales_order_id' => 'This Sales Order is already linked to an existing project.']);
            }

            $conversionData = array_filter([
                'name' => $validated['name'] ?? null,
                'owner_id' => $validated['owner_id'] ?? null,
                'manager_id' => $validated['manager_id'] ?? null,
                'start_date' => $validated['start_date'] ?? null,
                'end_date' => $validated['end_date'] ?? null,
                'priority' => $validated['priority'] ?? null,
                'status' => Project::STATUS_ACTIVE,
                'description' => $validated['description'] ?? null,
            ]);

            $project = $bridgeService->convertSalesOrderToProject($order, $conversionData);

            return redirect()
                ->route('projects.show', $project)
                ->with('success', __('projects.project_created_from_sales_order', ['order' => $order->sales_order_number]));
        }

        $project = $this->projects->create($validated);

        return redirect()
            ->route('projects.show', $project)
            ->with('success', 'Project successfully created!');
    }

    public function show(Project $project, Request $request): View
    {
        // Eager-load members once so policy checks, activeTeamCollaboratorsCount(), and collaborator widgets share one query.
        $project->load([
            'customer',
            'owner',
            'manager',
            'members' => fn ($q) => $q->with('user')->latest('id'),
        ]);

        $this->authorize('view', $project);

        $canManageMembers = auth()->user()->can('manage', [ProjectMember::class, $project]);
        $canManageMilestones = auth()->user()->can('manage', [Milestone::class, $project]);
        $canManageTaskLists = auth()->user()->can('manage', [TaskList::class, $project]);
        $canCreateTasks = auth()->user()->can('create', [Task::class, $project]);
        $canUpdateProject = auth()->user()->can('update', $project);
        $canViewIssues = auth()->user()->can('viewAny', [Issue::class, $project]);
        $canCreateIssues = auth()->user()->can('create', [Issue::class, $project]);
        $canViewDocuments = auth()->user()->can('viewAny', [ProjectDocument::class, $project]);
        $canUploadDocuments = auth()->user()->can('create', [ProjectDocument::class, $project]);
        $canViewReviews = auth()->user()->can('viewAny', [ProjectReview::class, $project]);
        $canCreateReviews = auth()->user()->can('create', [ProjectReview::class, $project]);
        $canViewCRs = auth()->user()->can('viewAny', [ChangeRequest::class, $project]);
        $canCreateCRs = auth()->user()->can('create', [ChangeRequest::class, $project]);
        $canViewBilling = auth()->user()->can('viewBilling', $project);
        $canGenerateInvoice = auth()->user()->can('generateInvoice', $project);

        $members = $project->members;
        $activeMembers = ($canManageMembers || $canManageMilestones || $canManageTaskLists || $canCreateTasks || $canUpdateProject || $canCreateIssues)
            ? $members->where('is_active', true)->values()
            : collect();
        $milestones = $this->milestones->list($project);
        if ($milestones->isNotEmpty()) {
            $blockedMilestones = app(\App\Domains\Projects\Repositories\TaskDependencyRepositoryInterface::class)
                ->blockedMilestoneIdsForProjects([$project->id]);
            $milestones->each(function (Milestone $milestone) use ($blockedMilestones) {
                $health = $this->milestones->resolveHealth($milestone, isset($blockedMilestones[$milestone->id]));
                $milestone->health_state = $health['state'];
                $milestone->health_reason = $health['reason'];
            });
        }
        $milestoneKpis = $this->milestones->buildKpiSummary($milestones);
        $taskLists = $this->taskLists->list($project);
        $selectedIssueTaskId = (int) old('task_id');
        $allTasks = ($canCreateIssues && $selectedIssueTaskId > 0)
            ? Task::query()
                ->where('project_id', $project->id)
                ->whereKey($selectedIssueTaskId)
                ->get(['id', 'task_code', 'title'])
            : collect();
        $tasksByList = collect();

        $issues = $canViewIssues
            ? $project->issues()->with(['reporter', 'assignee', 'task'])->latest()->get()
                ->each(fn (Issue $issue) => $issue->setRelation('project', $project))
            : collect();

        $documents = $canViewDocuments
            ? $project->documents()->with(['uploader', 'attachable'])->latest()->get()
                ->each(fn (ProjectDocument $document) => $document->setRelation('project', $project))
            : collect();

        $reviews = $canViewReviews
            ? $project->reviews()->with(['reviewer', 'creator', 'documents'])->latest('review_date')->latest('id')->get()
                ->each(fn (ProjectReview $review) => $review->setRelation('project', $project))
            : collect();

        $changeRequests = $canViewCRs
            ? $project->changeRequests()->with(['requester', 'approver', 'creator', 'review'])->latest('id')->get()
                ->each(fn (ChangeRequest $changeRequest) => $changeRequest->setRelation('project', $project))
            : collect();

        $billingService = app(\App\Domains\Projects\Services\ProjectBillingService::class);
        $billingSummary = $canViewBilling ? $billingService->getBillingSummary($project) : [];
        $unbilledTimeLogs = ($canViewBilling && $canGenerateInvoice) ? ($billingSummary['unbilled_logs'] ?? collect()) : collect();
        $unbilledMilestones = ($canViewBilling && $canGenerateInvoice) ? ($billingSummary['unbilled_milestones'] ?? collect()) : collect();
        $unbilledTasks = ($canViewBilling && $canGenerateInvoice) ? ($billingSummary['unbilled_tasks'] ?? collect()) : collect();
        $serviceProducts = ($canViewBilling && $canGenerateInvoice)
            ? \App\Domains\Inventory\Models\Product::where('tenant_id', $project->tenant_id)
                ->where('item_type', 'Service')
                ->where(function ($q) {
                    $q->whereNull('status')->orWhereIn('status', ['active', 'Active']);
                })
                ->orderBy('name')
                ->get()
            : collect();

        $taskFilters = array_filter(
            $request->only(['search', 'status', 'priority', 'assignee_id']),
            fn($value) => trim((string) $value) !== '',
        );
        $hasActiveTaskFilters = $taskFilters !== [];
        $filteredTasksByList = $tasksByList;

        $productionOrders = \App\Domains\Production\Models\ProductionOrder::query()
            ->where('tenant_id', $project->tenant_id)
            ->where(function ($q) use ($project) {
                $q->where('project_id', $project->id)
                    ->orWhereHas('projectTask', function ($tq) use ($project) {
                        $tq->where('project_id', $project->id);
                    });
            })
            ->with(['product', 'projectTask'])
            ->get();

        $manufacturingSummary = null;
        if ($productionOrders->isNotEmpty()) {
            $totalOrders = $productionOrders->count();
            $completedOrders = $productionOrders->where('status', \App\Domains\Production\Models\ProductionOrder::STATUS_COMPLETED)->count();
            $inProgressOrders = $productionOrders->whereIn('status', [
                \App\Domains\Production\Models\ProductionOrder::STATUS_IN_PROGRESS,
                \App\Domains\Production\Models\ProductionOrder::STATUS_RELEASED,
            ])->count();
            $pendingOrders = $productionOrders->where('status', \App\Domains\Production\Models\ProductionOrder::STATUS_DRAFT)->count();

            $orderedQuantity = (float) $productionOrders->sum('quantity_ordered');
            $producedQuantity = (float) $productionOrders->sum('quantity_produced');
            $overallProgress = $orderedQuantity > 0
                ? round(min(100.0, ($producedQuantity / $orderedQuantity) * 100), 1)
                : 0.0;

            $manufacturingSummary = [
                'total_orders' => $totalOrders,
                'completed_orders' => $completedOrders,
                'in_progress_orders' => $inProgressOrders,
                'pending_orders' => $pendingOrders,
                'ordered_quantity' => $orderedQuantity,
                'produced_quantity' => $producedQuantity,
                'overall_progress' => $overallProgress,
                'orders' => $productionOrders,
            ];
        }

        $mfgCost = 0.0;
        if ($manufacturingSummary) {
            $mfgCostData = app(\App\Domains\Projects\Services\ProjectReportService::class)->getProjectProductionCost($project, $productionOrders);
            $mfgCost = (float) ($mfgCostData['total_cost'] ?? 0.0);
            $manufacturingSummary['total_cost'] = $mfgCost;
            $manufacturingSummary['material_cost'] = (float) ($mfgCostData['material_cost'] ?? 0.0);
            $manufacturingSummary['labor_cost'] = (float) ($mfgCostData['labor_cost'] ?? 0.0);
        }

        $timesheetCost = (float) $project->timeLogs()->sum(DB::raw('hours * COALESCE(hourly_rate, 0)'));
        $totalCostConsumed = $timesheetCost + $mfgCost;

        $revisedBudget = (float) ($project->budget_amount ?? 0);
        $approvedCrBudget = (float) $changeRequests->where('status', 'Approved')->sum('impact_budget_amount');
        $baseBudgetAmount = max(0.0, $revisedBudget - $approvedCrBudget);

        $costPercent = $revisedBudget > 0 ? round(($totalCostConsumed / $revisedBudget) * 100, 1) : null;
        $isOverBudget = $revisedBudget > 0 && $totalCostConsumed > $revisedBudget;

        $costSummary = [
            'total_consumed' => $totalCostConsumed,
            'mfg_cost' => $mfgCost,
            'timesheet_cost' => $timesheetCost,
            'base_budget' => $baseBudgetAmount,
            'cr_budget' => $approvedCrBudget,
            'revised_budget' => $revisedBudget,
            'percent' => $costPercent,
            'is_over_budget' => $isOverBudget,
        ];

        return view('modules.projects.show', [
            'project' => $project,
            'manufacturingSummary' => $manufacturingSummary,
            'costSummary' => $costSummary,
            'members' => $members,
            'canManageMembers' => $canManageMembers,
            'canUpdateProject' => $canUpdateProject,
            'canViewIssues' => $canViewIssues,
            'canCreateIssues' => $canCreateIssues,
            'canViewDocuments' => $canViewDocuments,
            'canUploadDocuments' => $canUploadDocuments,
            'canViewReviews' => $canViewReviews,
            'canCreateReviews' => $canCreateReviews,
            'canViewCRs' => $canViewCRs,
            'canCreateCRs' => $canCreateCRs,
            'canViewBilling' => $canViewBilling,
            'canGenerateInvoice' => $canGenerateInvoice,
            'canCloseProject' => auth()->user()->can('close', $project),
            'billingSummary' => $billingSummary,
            'unbilledTimeLogs' => $unbilledTimeLogs,
            'unbilledMilestones' => $unbilledMilestones,
            'unbilledTasks' => $unbilledTasks,
            'serviceProducts' => $serviceProducts,
            'statusTransitions' => $canUpdateProject ? $this->projects->availableStatusTransitions($project) : [],
            'customers' => $canUpdateProject ? Customer::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'activeMemberOptions' => $activeMembers->pluck('user'),
            'milestones' => $milestones,
            'milestoneKpis' => $milestoneKpis,
            'canManageMilestones' => $canManageMilestones,
            'taskLists' => $taskLists,
            'canManageTaskLists' => $canManageTaskLists,
            'tasksByList' => $filteredTasksByList,
            'allTasks' => $allTasks->keyBy('id'),
            'issues' => $issues,
            'documents' => $documents,
            'reviews' => $reviews,
            'changeRequests' => $changeRequests,
            'taskFilters' => $taskFilters,
            'hasActiveTaskFilters' => $hasActiveTaskFilters,
            'taskStatuses' => Task::STATUSES,
            'taskPriorities' => Task::PRIORITIES,
            'canCreateTasks' => $canCreateTasks,
            'dashboard' => $this->projects->dashboardStatsSummary($project, $taskLists, $milestones, $members),
            'recentActivities' => $this->activity->forProject($project, 5),
            'activeMembers' => $activeMembers,
            'tenantUsers' => ($canManageMembers || $canManageMilestones || $canManageTaskLists)
                ? User::query()->where('tenant_id', $project->tenant_id)->orderBy('name')->get(['id', 'name', 'email'])
                : collect(),
        ]);
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $project = $this->projects->update($project, $request->validated());

        return redirect()
            ->route('projects.show', $project)
            ->with('success', 'Project successfully updated!');
    }

    public function destroy(Project $project): RedirectResponse
    {
        $this->authorize('delete', $project);

        $this->projects->delete($project);

        return redirect()
            ->route('projects.index')
            ->with('success', 'Project successfully deleted.');
    }

    public function bulkAction(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'in:delete'],
            'ids'    => ['required', 'array', 'min:1'],
            'ids.*'  => ['required', 'integer'],
        ]);

        $ids = $validated['ids'];
        $tenantId = require_tenant_id();
        $projects = Project::whereIn('id', $ids)->where('tenant_id', $tenantId)->get();

        $successCount = 0;
        $failedCount = 0;

        foreach ($projects as $project) {
            if (auth()->user()->can('delete', $project)) {
                $this->projects->delete($project);
                $successCount++;
            } else {
                $failedCount++;
            }
        }

        if ($successCount === 0) {
            return redirect()
                ->route('projects.index')
                ->with('error', 'No projects could be deleted. Check your permissions.');
        }

        if ($failedCount > 0) {
            return redirect()
                ->route('projects.index')
                ->with('success', "Successfully deleted {$successCount} project(s). {$failedCount} project(s) could not be deleted due to permission rules.");
        }

        return redirect()
            ->route('projects.index')
            ->with('success', "Successfully deleted {$successCount} project(s).");
    }

    public function updateField(Request $request, Project $project): JsonResponse
    {
        return $this->handleInlineFieldUpdate($request, $project);
    }

    /**
     * Option 1: Owner Direct Override with Impact Confirmation.
     * Allows the Project Owner or Administrator to amend locked contractual settings
     * (billing_method, budget_type, customer_id) mid-project with mandatory audit reason logging.
     */
    public function amendContract(Request $request, Project $project): JsonResponse
    {
        $this->authorize('update', $project);

        $isOwnerOrAdmin = (int) $project->owner_id === (int) auth()->id()
            || auth()->user()?->hasRole('admin', 'super_admin', 'tenant_owner')
            || (bool) auth()->user()?->is_admin;

        if (!$isOwnerOrAdmin) {
            return response()->json([
                'message' => __('projects.only_owner_can_amend_contract'),
            ], 403);
        }

        $validated = $request->validate([
            'field' => ['required', 'string', Rule::in(['billing_method', 'budget_type', 'customer_id'])],
            'value' => ['nullable'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $field = $validated['field'];
        $value = $validated['value'];
        $reason = trim($validated['reason']);

        $value = ($value === '' || $value === null) ? null : $value;

        if ($field === 'billing_method' && $value !== null) {
            if (!in_array($value, Project::BILLING_METHODS, true)) {
                return response()->json(['message' => 'Invalid billing method selected.'], 422);
            }
        } elseif ($field === 'budget_type' && $value !== null) {
            if (!in_array($value, Project::BUDGET_TYPES, true)) {
                return response()->json(['message' => 'Invalid budget type selected.'], 422);
            }
        } elseif ($field === 'customer_id' && $value !== null) {
            $value = (int) $value;
            $customerExists = Customer::where('id', $value)
                ->where('tenant_id', $project->tenant_id)
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
                ->exists();
            if (!$customerExists) {
                return response()->json(['message' => 'Invalid customer selected.'], 422);
            }
        }

        $oldValue = $project->{$field};
        if ((string) $oldValue === (string) $value) {
            return response()->json([
                'message' => __('projects.amend_value_same_as_current'),
            ], 422);
        }

        $fieldLabel = match ($field) {
            'billing_method' => __('projects.billing_method'),
            'budget_type' => __('projects.budget_type'),
            'customer_id' => __('projects.client'),
            default => $field,
        };

        $formatValueLabel = function ($f, $val) use ($project) {
            if (empty($val)) return __('projects.none_option');
            if ($f === 'billing_method') return __('projects.billing_methods.' . $val);
            if ($f === 'budget_type') return __('projects.budget_types.' . $val);
            if ($f === 'customer_id') return Customer::find($val)?->name ?? (string) $val;
            return (string) $val;
        };

        $oldLabel = $formatValueLabel($field, $oldValue);
        $newLabel = $formatValueLabel($field, $value);

        DB::transaction(function () use ($project, $field, $value, $fieldLabel, $oldLabel, $newLabel, $reason, $oldValue) {
            $this->projects->updateField($project, $field, $value);

            $this->activity->record(
                $project,
                'project.contract_amended',
                __('projects.contract_amended_title', [
                    'field' => $fieldLabel,
                    'from' => $oldLabel,
                    'to' => $newLabel,
                ]),
                $reason,
                $project,
                [
                    'field' => $field,
                    'old_value' => $oldValue,
                    'new_value' => $value,
                    'old_label' => $oldLabel,
                    'new_label' => $newLabel,
                    'reason' => $reason,
                    'amended_by' => auth()->user()?->name ?? 'System',
                ]
            );
        });

        return response()->json([
            'success' => true,
            'message' => __('projects.contract_amended_success', ['field' => $fieldLabel]),
            'field' => $field,
            'value' => $value,
            'should_reload' => true,
        ]);
    }

    protected function inlineFieldSchema(): array
    {
        $project = request()->route('project');

        return [
            'name' => [
                'rules' => ['required', 'string', 'max:255'],
                'handler' => fn(Project $project, $value) => $this->projects->updateField($project, 'name', $value),
            ],
            'description' => [
                'rules' => ['nullable', 'string'],
                'handler' => fn(Project $project, $value) => $this->projects->updateField($project, 'description', $value),
            ],
            'budget_amount' => [
                'rules' => ['nullable', 'numeric', 'min:0'],
                'handler' => fn(Project $project, $value) => $this->projects->updateField(
                    $project,
                    'budget_amount',
                    $value !== null && $value !== '' ? convert_to_base((float) $value) : null
                ),
            ],
            'budget_hours' => [
                'rules' => ['nullable', 'numeric', 'min:0'],
                'handler' => fn(Project $project, $value) => $this->projects->updateField($project, 'budget_hours', $value),
            ],
            'start_date' => [
                'rules' => ['required', 'date'],
                'handler' => function (Project $project, $value) {
                    if ($project->end_date && Carbon::parse($value)->gt($project->end_date)) {
                        throw ValidationException::withMessages([
                            'value' => 'The start date must be a date before or equal to end date.',
                        ]);
                    }

                    return $this->projects->updateField($project, 'start_date', $value)?->format('Y-m-d');
                },
            ],
            'end_date' => [
                'rules' => ['nullable', 'date'],
                'handler' => function (Project $project, $value) {
                    if ($value !== null && $project->start_date && Carbon::parse($value)->lt($project->start_date)) {
                        throw ValidationException::withMessages([
                            'value' => 'The end date must be a date after or equal to start date.',
                        ]);
                    }

                    return $this->projects->updateField($project, 'end_date', $value)?->format('Y-m-d');
                },
            ],
            'priority' => [
                'rules' => ['required', Rule::in(Project::PRIORITIES)],
                'handler' => fn(Project $project, $value) => $this->projects->updateField($project, 'priority', $value),
            ],
            'status' => [
                'rules' => ['required', Rule::in(Project::STATUSES)],
                'handler' => fn(Project $project, $value) => $this->projects->changeStatus($project, $value, 'value')->status,
            ],
            'customer_id' => [
                'rules' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('tenant_id', require_tenant_id())],
                'handler' => function (Project $project, $value) {
                    if ($project->isContractLocked() && (int) $value !== (int) $project->customer_id) {
                        throw ValidationException::withMessages([
                            'value' => $project->contractLockReason(),
                        ]);
                    }

                    return $this->projects->updateField($project, 'customer_id', $value);
                },
            ],
            'owner_id' => [
                'rules' => ['required', 'integer', $this->members->activeCollaboratorRule($project)],
                'handler' => function (Project $project, $value) {
                    $this->members->ensureCollaborator($project, (int) $value);

                    return $this->projects->updateField($project, 'owner_id', $value);
                },
            ],
            'manager_id' => [
                'rules' => ['nullable', 'integer', $this->members->activeCollaboratorRule($project)],
                'handler' => function (Project $project, $value) {
                    if ($value !== null) {
                        $this->members->ensureCollaborator($project, (int) $value);
                    }

                    return $this->projects->updateField($project, 'manager_id', $value);
                },
            ],
            'budget_type' => [
                'rules' => ['nullable', Rule::in(Project::BUDGET_TYPES)],
                'handler' => function (Project $project, $value) {
                    if ($project->isContractLocked() && $value !== $project->budget_type) {
                        throw ValidationException::withMessages([
                            'value' => $project->contractLockReason(),
                        ]);
                    }

                    return $this->projects->updateField($project, 'budget_type', $value);
                },
            ],
            'billing_method' => [
                'rules' => ['nullable', Rule::in(Project::BILLING_METHODS)],
                'handler' => function (Project $project, $value) {
                    if ($project->isContractLocked() && $value !== $project->billing_method) {
                        throw ValidationException::withMessages([
                            'value' => $project->contractLockReason(),
                        ]);
                    }

                    return $this->projects->updateField($project, 'billing_method', $value);
                },
            ],
        ];
    }
}
