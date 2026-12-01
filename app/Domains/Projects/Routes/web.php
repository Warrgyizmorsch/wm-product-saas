<?php

use App\Domains\Projects\Controllers\IssueController;
use App\Domains\Projects\Controllers\MilestoneController;
use App\Domains\Projects\Controllers\ProjectActivityLogController;
use App\Domains\Projects\Controllers\ProjectBillingController;
use App\Domains\Projects\Controllers\ProjectClosureController;
use App\Domains\Projects\Controllers\ProjectController;
use App\Domains\Projects\Controllers\ProjectDashboardController;
use App\Domains\Projects\Controllers\ProjectDocumentController;
use App\Domains\Projects\Controllers\ProjectMemberController;
use App\Domains\Projects\Controllers\ProjectReportController;
use App\Domains\Projects\Controllers\ProjectReviewController;
use App\Domains\Projects\Controllers\ProjectScheduleController;
use App\Domains\Projects\Controllers\ChangeRequestController;
use App\Domains\Projects\Controllers\SubTaskController;
use App\Domains\Projects\Controllers\TaskController;
use App\Domains\Projects\Controllers\TaskDependencyController;
use App\Domains\Projects\Controllers\TaskListController;
use App\Domains\Projects\Controllers\TimeLogController;
use App\Domains\Projects\Controllers\TimesheetApprovalController;
use Illuminate\Support\Facades\Route;


Route::prefix('projects')
    ->as('projects.')
    ->middleware('throttle:120,1,projects')
    ->group(function (): void {
        Route::get('dashboard', [ProjectDashboardController::class, 'index'])->name('dashboard');
        Route::get('dashboard/export/{format}', [ProjectDashboardController::class, 'export'])
            ->middleware('throttle:30,1,projects_export')
            ->name('dashboard.export')
            ->whereIn('format', ['csv', 'xlsx']);

        Route::prefix('reports')->as('reports.')->group(function (): void {
            Route::get('/', [ProjectReportController::class, 'index'])->name('index');
            Route::get('summary', [ProjectReportController::class, 'summary'])->name('summary');
            Route::get('task-status', [ProjectReportController::class, 'taskStatus'])->name('task-status');
            Route::get('resource-utilization', [ProjectReportController::class, 'resourceUtilization'])->name('resource-utilization');
            Route::get('timesheet-billability', [ProjectReportController::class, 'timesheetBillability'])->name('timesheet-billability');
            Route::get('issue-defect-density', [ProjectReportController::class, 'issueDefectDensity'])->name('issue-defect-density');
            Route::get('milestone-variance', [ProjectReportController::class, 'milestoneVariance'])->name('milestone-variance');
            Route::get('budget-cost', [ProjectReportController::class, 'budgetCost'])->name('budget-cost');
            Route::get('{report}/export/{format}', [ProjectReportController::class, 'export'])
                ->middleware('throttle:30,1,projects_export')
                ->name('export')
                ->whereIn('report', ['summary', 'task-status', 'resource-utilization', 'timesheet-billability', 'issue-defect-density', 'milestone-variance', 'budget-cost'])
                ->whereIn('format', ['xlsx', 'csv']);
        });

        Route::get('/', [ProjectController::class, 'index'])->name('index');
        Route::post('/', [ProjectController::class, 'store'])->name('store');
        Route::post('bulk-action', [ProjectController::class, 'bulkAction'])->name('bulk-action');

        Route::get('export', [ProjectController::class, 'export'])
            ->middleware('throttle:30,1,projects_export')
            ->name('export');

        Route::get('lookups/clients', [ProjectController::class, 'searchClients'])->name('lookups.clients');
        Route::get('lookups/owners', [ProjectController::class, 'searchOwners'])->name('lookups.owners');
        Route::get('{project}/lookups/tasks', [ProjectController::class, 'searchTasks'])->name('lookups.tasks');

        Route::get('milestones', [MilestoneController::class, 'index'])->name('milestones.index');
        Route::get('tasks', [TaskController::class, 'index'])->name('tasks.index');
        Route::get('timesheets/approval', [TimesheetApprovalController::class, 'index'])->name('timesheets.approval');
        Route::patch('timesheets/{timeLog}/approve', [TimesheetApprovalController::class, 'approve'])->name('timesheets.approve');
        Route::patch('timesheets/{timeLog}/reject', [TimesheetApprovalController::class, 'reject'])->name('timesheets.reject');


        Route::get('{project}', [ProjectController::class, 'show'])->name('show');
        Route::put('{project}', [ProjectController::class, 'update'])->name('update');
        Route::patch('{project}/field', [ProjectController::class, 'updateField'])->name('field');
        Route::post('{project}/amend-contract', [ProjectController::class, 'amendContract'])->name('amend-contract');
        Route::delete('{project}', [ProjectController::class, 'destroy'])->name('destroy');

        Route::get('{project}/closure-check', [ProjectClosureController::class, 'checkGates'])->name('closure.check');
        Route::post('{project}/close', [ProjectClosureController::class, 'close'])->name('close');

        Route::get('{project}/activity', [ProjectActivityLogController::class, 'index'])->name('activity');

        Route::prefix('{project}/members')
            ->as('members.')
            ->group(function (): void {
                Route::post('/', [ProjectMemberController::class, 'store'])->name('store');
                Route::put('{member}', [ProjectMemberController::class, 'update'])->name('update');
                Route::patch('{member}/toggle-active', [ProjectMemberController::class, 'toggleActive'])->name('toggle-active');
                Route::delete('{member}', [ProjectMemberController::class, 'destroy'])->name('destroy');
            });

        Route::prefix('{project}/collaborators')
            ->as('collaborators.')
            ->group(function (): void {
                Route::get('search', [ProjectMemberController::class, 'searchCollaborators'])->name('search');
                Route::post('/', [ProjectMemberController::class, 'storeCollaborator'])->name('store');
                Route::get('{member}/tasks', [ProjectMemberController::class, 'getCollaboratorActiveTasks'])->name('active-tasks');
                Route::delete('{member}', [ProjectMemberController::class, 'destroyCollaborator'])->name('destroy');
            });

        Route::prefix('{project}/milestones')
            ->as('milestones.')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('{milestone}', [MilestoneController::class, 'show'])->name('show');
                Route::post('/', [MilestoneController::class, 'store'])->name('store');
                Route::put('{milestone}', [MilestoneController::class, 'update'])->name('update');
                Route::patch('{milestone}/field', [MilestoneController::class, 'updateField'])->name('field');
                Route::delete('{milestone}', [MilestoneController::class, 'destroy'])->name('destroy');
            });

        Route::prefix('{project}/tasklists')
            ->as('tasklists.')
            ->scopeBindings()
            ->group(function (): void {
                Route::post('/', [TaskListController::class, 'store'])->name('store');
                Route::put('{taskList}', [TaskListController::class, 'update'])->name('update');
                Route::delete('{taskList}', [TaskListController::class, 'destroy'])->name('destroy');
                Route::patch('{taskList}/move-up', [TaskListController::class, 'moveUp'])->name('move-up');
                Route::patch('{taskList}/move-down', [TaskListController::class, 'moveDown'])->name('move-down');
            });

        Route::prefix('{project}/tasks')
            ->as('tasks.')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('{task}', [TaskController::class, 'show'])->name('show');
                Route::post('/', [TaskController::class, 'store'])->name('store');
                Route::put('{task}', [TaskController::class, 'update'])->name('update');
                Route::patch('{task}/field', [TaskController::class, 'updateField'])->name('field');
                Route::delete('{task}', [TaskController::class, 'destroy'])->name('destroy');
                Route::patch('{task}/status', [TaskController::class, 'updateStatus'])->name('update-status');
                Route::patch('{task}/assign', [TaskController::class, 'assign'])->name('assign');
                Route::post('{task}/link-production-order', [TaskController::class, 'linkProductionOrder'])->name('link-production-order');
                Route::delete('{task}/production-orders/{productionOrder}', [TaskController::class, 'unlinkProductionOrder'])->name('unlink-production-order');
                Route::post('{task}/link-purchase-requisition', [TaskController::class, 'linkPurchaseRequisition'])->name('link-purchase-requisition');
                Route::delete('{task}/purchase-requisitions/{requisitionItem}', [TaskController::class, 'unlinkPurchaseRequisition'])->name('unlink-purchase-requisition');

                Route::prefix('{task}/subtasks')
                    ->as('subtasks.')
                    ->scopeBindings()
                    ->group(function (): void {
                        Route::post('/', [SubTaskController::class, 'store'])->name('store');
                        Route::put('{subTask}', [SubTaskController::class, 'update'])->name('update');
                        Route::patch('{subTask}/toggle-complete', [SubTaskController::class, 'toggleComplete'])->name('toggle-complete');
                        Route::delete('{subTask}', [SubTaskController::class, 'destroy'])->name('destroy');
                    });

                Route::prefix('{task}/dependencies')
                    ->as('dependencies.')
                    ->scopeBindings()
                    ->group(function (): void {
                        Route::post('/', [TaskDependencyController::class, 'store'])->name('store');
                        Route::delete('{dependency}', [TaskDependencyController::class, 'destroy'])->name('destroy');
                    });

                Route::prefix('{task}/timelogs')
                    ->as('timelogs.')
                    ->scopeBindings()
                    ->group(function (): void {
                        Route::get('/', [TimeLogController::class, 'index'])->name('index');
                        Route::post('/', [TimeLogController::class, 'store'])->name('store');
                        Route::put('{timeLog}', [TimeLogController::class, 'update'])->name('update');
                        Route::delete('{timeLog}', [TimeLogController::class, 'destroy'])->name('destroy');
                    });
            });

        Route::prefix('{project}/issues')
            ->as('issues.')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('/', [IssueController::class, 'index'])->name('index');
                Route::post('/', [IssueController::class, 'store'])->name('store');
                Route::get('{issue}', [IssueController::class, 'show'])->name('show');
                Route::put('{issue}', [IssueController::class, 'update'])->name('update');
                Route::patch('{issue}/field', [IssueController::class, 'updateField'])->name('field');
                Route::post('{issue}/retest', [IssueController::class, 'retest'])->name('retest');
                Route::delete('{issue}', [IssueController::class, 'destroy'])->name('destroy');
            });

        Route::prefix('{project}/documents')
            ->as('documents.')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('/', [ProjectDocumentController::class, 'index'])->name('index');
                Route::post('/', [ProjectDocumentController::class, 'store'])->name('store');
                Route::get('{document}/preview', [ProjectDocumentController::class, 'preview'])->name('preview');
                Route::get('{document}/download', [ProjectDocumentController::class, 'download'])->name('download');
                Route::delete('{document}', [ProjectDocumentController::class, 'destroy'])->name('destroy');
            });

        Route::prefix('{project}/reviews')
            ->as('reviews.')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('/', [ProjectReviewController::class, 'index'])->name('index');
                Route::post('/', [ProjectReviewController::class, 'store'])->name('store');
                Route::match(['post', 'patch'], '{review}/signoff', [ProjectReviewController::class, 'signoff'])->name('signoff');
                Route::get('{review}/signoff', fn ($project) => redirect()->to(route('projects.show', $project) . '?tab=reviews'));
                Route::delete('{review}', [ProjectReviewController::class, 'destroy'])->name('destroy');
            });

        Route::prefix('{project}/change-requests')
            ->as('change-requests.')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('/', [ChangeRequestController::class, 'index'])->name('index');
                Route::post('/', [ChangeRequestController::class, 'store'])->name('store');
                Route::match(['post', 'patch'], '{changeRequest}/approve', [ChangeRequestController::class, 'approve'])->name('approve');
                Route::get('{changeRequest}/approve', fn ($project) => redirect()->to(route('projects.show', $project) . '?tab=reviews'));
                Route::match(['post', 'patch'], '{changeRequest}/reject', [ChangeRequestController::class, 'reject'])->name('reject');
                Route::get('{changeRequest}/reject', fn ($project) => redirect()->to(route('projects.show', $project) . '?tab=reviews'));
                Route::match(['post', 'patch'], '{changeRequest}/implement', [ChangeRequestController::class, 'markImplemented'])->name('implement');
                Route::get('{changeRequest}/implement', fn ($project) => redirect()->to(route('projects.show', $project) . '?tab=reviews'));
                Route::match(['post', 'patch'], '{changeRequest}/mark-implemented', [ChangeRequestController::class, 'markImplemented'])->name('mark-implemented');
                Route::delete('{changeRequest}', [ChangeRequestController::class, 'destroy'])->name('destroy');
            });

        Route::prefix('{project}/timeline')
            ->as('timeline.')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('/', [ProjectScheduleController::class, 'index'])->name('index');
                Route::get('data', [ProjectScheduleController::class, 'data'])->name('data');
                Route::match(['post', 'patch'], 'tasks/{task}/reschedule', [ProjectScheduleController::class, 'reschedule'])->name('reschedule');
            });

        Route::prefix('{project}/billing')
            ->as('billing.')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('/', [ProjectBillingController::class, 'index'])->name('index');
                Route::post('preview', [ProjectBillingController::class, 'preview'])->name('preview');
                Route::post('invoices', [ProjectBillingController::class, 'store'])->name('store');
            });

    });
