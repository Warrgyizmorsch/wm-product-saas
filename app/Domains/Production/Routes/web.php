<?php

use App\Domains\Production\Controllers\AlertController;
use App\Domains\Production\Controllers\AnalyticsController;
use App\Domains\Production\Controllers\AndonController;
use App\Domains\Production\Controllers\BatchProductionController;
use App\Domains\Production\Controllers\CalendarController;
use App\Domains\Production\Controllers\CapacityController;
use App\Domains\Production\Controllers\CapaController;
use App\Domains\Production\Controllers\DeviationController;
use App\Domains\Production\Controllers\DowntimeController;
use App\Domains\Production\Controllers\KpiTargetController;
use App\Domains\Production\Controllers\LabelController;
use App\Domains\Production\Controllers\LotTraceabilityController;
use App\Domains\Production\Controllers\MachineController;
use App\Domains\Production\Controllers\MachineDashboardController;
use App\Domains\Production\Controllers\MachineStateController;
use App\Domains\Production\Controllers\ManufacturingDashboardController;
use App\Domains\Production\Controllers\MesController;
use App\Domains\Production\Controllers\NcrController;
use App\Domains\Production\Controllers\OperatorAssignmentController;
use App\Domains\Production\Controllers\OperatorSkillController;
use App\Domains\Production\Controllers\ProductionBomController;
use App\Domains\Production\Controllers\ProductionOrderController;
use App\Domains\Production\Controllers\ProductionPlanController;
use App\Domains\Production\Controllers\ProductionScheduleController;
use App\Domains\Production\Controllers\ProductionTimelineController;
use App\Domains\Production\Controllers\QualityDashboardController;
use App\Domains\Production\Controllers\QualityInspectionController;
use App\Domains\Production\Controllers\QualityPlanController;
use App\Domains\Production\Controllers\ReportsController;
use App\Domains\Production\Controllers\ReworkController;
use App\Domains\Production\Controllers\RoutingController;
use App\Domains\Production\Controllers\ScanLogController;
use App\Domains\Production\Controllers\ScannerController;
use App\Domains\Production\Controllers\ScrapController;
use App\Domains\Production\Controllers\SerialNumberController;
use App\Domains\Production\Controllers\ShiftController;
use App\Domains\Production\Controllers\WipController;
use App\Domains\Production\Controllers\WorkCenterController;
use App\Domains\Production\Controllers\WorkCenterSectionController;
use App\Domains\Production\Controllers\ExternalWorkerPayGradeController;
use App\Domains\Production\Controllers\ExternalWorkerAllocationController;
use App\Domains\Production\Controllers\WorkCenterEmployeeController;
use App\Domains\Production\Controllers\SectionManualProductionController;
use App\Domains\Production\Controllers\WorkCenterDashboardController;
use App\Domains\Production\Controllers\ProductionDashboardController;
use App\Domains\Production\Controllers\ProductionImportExportController;
use App\Domains\Production\Controllers\MaintenanceDashboardController;
use App\Domains\Production\Controllers\PmScheduleController;
use App\Domains\Production\Controllers\MaintenanceWorkOrderController;
use Illuminate\Support\Facades\Route;

Route::prefix('production')
    ->as('production.')
    ->group(function (): void {

        // ── Main Dashboard ────────────────────────────────────────────────────
        Route::get('dashboard', [ProductionDashboardController::class, 'index'])->name('dashboard');

        // ── Planning Exceptions & Routing Variance ────────────────────────────
        Route::get('variances', [\App\Domains\Production\Controllers\ProductionVarianceController::class, 'index'])->name('variances.index');
        Route::get('orders/{order}/variance', [\App\Domains\Production\Controllers\ProductionVarianceController::class, 'show'])->name('orders.variance');
        Route::post('variances/create-eco', [\App\Domains\Production\Controllers\ProductionVarianceController::class, 'createEco'])->name('variances.create-eco');

        // ── Subcontract Settings (SF-6: the PR / PO workflow mode + auto-approval limit, read by "Raise PR / PO") ──
        // (the Production Settings page was removed at the user's request, 2026-12-01; the remnant-policy save route
        //  existed before it, without a screen, and stays so)
        Route::get('settings/subcontract', [\App\Domains\Production\Controllers\ProductionSettingsController::class, 'subcontract'])->name('settings.subcontract');
        Route::post('settings/subcontract', [\App\Domains\Production\Controllers\ProductionSettingsController::class, 'updateSubcontract'])->name('settings.subcontract.update');
        Route::post('settings/remnant-policy', [\App\Domains\Production\Controllers\ProductionSettingsController::class, 'updateRemnantPolicy'])->name('settings.remnant-policy.update');

        // ── Subcontract Analytics & Vendor SLA ──────────────────────────────
        Route::get('subcontract/analytics', [\App\Domains\Production\Controllers\SubcontractAnalyticsController::class, 'index'])->name('subcontract.analytics');

        // ── Subcontract Delivery Challans (Gate Pass) ─────────────────────────
        Route::get('subcontract/delivery-challans', [\App\Domains\Production\Controllers\SubcontractDeliveryChallanController::class, 'index'])->name('subcontract.delivery-challans.index');
        Route::get('subcontract/delivery-challans/create', [\App\Domains\Production\Controllers\SubcontractDeliveryChallanController::class, 'create'])->name('subcontract.delivery-challans.create');
        Route::get('subcontract/delivery-challans/check-stock', [\App\Domains\Production\Controllers\SubcontractDeliveryChallanController::class, 'checkStock'])->name('subcontract.delivery-challans.check-stock');
        Route::post('subcontract/delivery-challans', [\App\Domains\Production\Controllers\SubcontractDeliveryChallanController::class, 'store'])->name('subcontract.delivery-challans.store');
        Route::get('subcontract/delivery-challans/{challan}', [\App\Domains\Production\Controllers\SubcontractDeliveryChallanController::class, 'show'])->name('subcontract.delivery-challans.show');
        Route::get('subcontract/delivery-challans/{challan}/print', [\App\Domains\Production\Controllers\SubcontractDeliveryChallanController::class, 'print'])->name('subcontract.delivery-challans.print');
        Route::post('subcontract/delivery-challans/{challan}/dispatch', [\App\Domains\Production\Controllers\SubcontractDeliveryChallanController::class, 'dispatch'])->name('subcontract.delivery-challans.dispatch');
        // SF-4: the one receipt page (Subcontracting menu, order screen and MES floor all open it — no popup)
        Route::get('subcontract/receipts/create', [\App\Domains\Production\Controllers\SubcontractReceiptController::class, 'create'])->name('subcontract.receipts.create');
        Route::post('subcontract/receipts', [\App\Domains\Production\Controllers\SubcontractReceiptController::class, 'store'])->name('subcontract.receipts.store');

        // ── Import/Export (Centralized Master Data) ───────────────────────────
        Route::get('import-export/download-template/{type}', [ProductionImportExportController::class, 'downloadTemplate'])
            ->name('import-export.download-template');
        Route::match(['get', 'post'], 'import-export/import-preview/{type}', [ProductionImportExportController::class, 'importPreview'])
            ->name('import-export.import-preview');
        Route::match(['get', 'post'], 'import-export/import-confirm/{type}', [ProductionImportExportController::class, 'importConfirm'])
            ->name('import-export.import-confirm');
        Route::get('import-export/export/{type}', [ProductionImportExportController::class, 'export'])
            ->name('import-export.export');

        Route::get('track-status', function () {
            abort_unless(app()->environment(['local', 'testing']) || auth()->user()?->role === 'super_admin', 403);

            return view('modules.production.track-status');
        })->name('track-status');

        // ── BOM ───────────────────────────────────────────────────────────────
        Route::get('boms/check-child/{productId}', [ProductionBomController::class, 'checkChildBom'])->name('boms.check-child');
        Route::get('boms/{bom}/explosion', [ProductionBomController::class, 'explosion'])->name('boms.explosion');
        Route::post('boms/{bom}/create-revision', [ProductionBomController::class, 'createRevision'])->name('boms.create-revision');
        Route::post('boms/{bom}/submit', [ProductionBomController::class, 'submitApproval'])->name('boms.submit');
        Route::post('boms/{bom}/approve', [ProductionBomController::class, 'approve'])->name('boms.approve');
        Route::post('boms/{bom}/reject', [ProductionBomController::class, 'reject'])->name('boms.reject');
        Route::post('boms/{bom}/cancel', [ProductionBomController::class, 'cancel'])->name('boms.cancel');
        Route::post('boms/{bom}/duplicate', [ProductionBomController::class, 'duplicateVersion'])->name('boms.duplicate');
        Route::post('boms/bulk-action', [ProductionBomController::class, 'bulkAction'])->name('boms.bulk-action');
        Route::resource('boms', ProductionBomController::class);

        // ── Work Centers ──────────────────────────────────────────────────────
        Route::post('work-centers/bulk-action', [WorkCenterController::class, 'bulkAction'])->name('work-centers.bulk-action');
        Route::post('work-centers/{work_center}/recalculate-now', [WorkCenterController::class, 'recalculateNow'])->name('work-centers.recalculate-now');
        Route::post('work-centers/{work_center}/countdown-duration', [WorkCenterController::class, 'updateCountdownDuration'])->name('work-centers.countdown-duration');
        Route::get('work-centers/{work_center}/calculation-details', [WorkCenterController::class, 'calculationDetails'])->name('work-centers.calculation-details');
        // WC-IMPL-20: read-only rendered modal for one exact snapshot (never calculates)
        Route::get('work-centers/{work_center}/snapshots/{snapshot}/modal', [WorkCenterController::class, 'workCenterSnapshotModal'])
            ->whereNumber(['work_center', 'snapshot'])->name('work-centers.snapshots.modal');
        Route::get('work-centers/{work_center}/sections/{section}/snapshots/{snapshot}/modal', [WorkCenterController::class, 'sectionSnapshotModal'])
            ->whereNumber(['work_center', 'section', 'snapshot'])->name('work-centers.sections.snapshots.modal');
        Route::resource('work-centers', WorkCenterController::class);

        // ── Work Center Sections ──────────────────────────────────────────────
        Route::get('sections/by-work-center/{workCenter}', [WorkCenterSectionController::class, 'byWorkCenter'])->name('work-center-sections.by-work-center');
        Route::get('sections/{section}/resources', [WorkCenterSectionController::class, 'resources'])->name('sections.resources');
        Route::patch('work-center-sections/{section}/manual-production', [WorkCenterSectionController::class, 'updateManualProduction'])->name('work-center-sections.update-manual-production');
        Route::post('work-center-sections/{section}/manual-productions', [SectionManualProductionController::class, 'store'])->name('work-center-sections.manual-productions.store');
        Route::put('manual-productions/{batch}', [SectionManualProductionController::class, 'update'])->name('manual-productions.update');
        Route::patch('manual-productions/{batch}/toggle-status', [SectionManualProductionController::class, 'toggleStatus'])->name('manual-productions.toggle-status');
        Route::delete('manual-productions/{batch}', [SectionManualProductionController::class, 'destroy'])->name('manual-productions.destroy');
        Route::resource('work-center-sections', WorkCenterSectionController::class);

        // ── External Worker Pay Grades ────────────────────────────────────────
        Route::patch('pay-grades/{payGrade}/toggle-status', [ExternalWorkerPayGradeController::class, 'toggleStatus'])->name('pay-grades.toggle-status');
        Route::resource('pay-grades', ExternalWorkerPayGradeController::class);

        // ── External Worker Allocations ───────────────────────────────────────
        Route::post('external-worker-allocations', [ExternalWorkerAllocationController::class, 'store'])->name('external-worker-allocations.store');
        Route::patch('external-worker-allocations/{allocation}/quantity', [ExternalWorkerAllocationController::class, 'updateQuantity'])->name('external-worker-allocations.quantity');
        Route::patch('external-worker-allocations/{allocation}/toggle-status', [ExternalWorkerAllocationController::class, 'toggleStatus'])->name('external-worker-allocations.toggle-status');
        Route::delete('external-worker-allocations/{allocation}', [ExternalWorkerAllocationController::class, 'destroy'])->name('external-worker-allocations.destroy');


        // ── Work Center Internal Employee Assignments ────────────────────────
        Route::post('work-center-employees', [WorkCenterEmployeeController::class, 'store'])->name('work-center-employees.store');
        Route::patch('work-center-employees/{assignment}/toggle-status', [WorkCenterEmployeeController::class, 'toggleStatus'])->name('work-center-employees.toggle-status');
        Route::delete('work-center-employees/{assignment}', [WorkCenterEmployeeController::class, 'destroy'])->name('work-center-employees.destroy');

        // ── Machines (AJAX endpoint must be before resource to avoid routing conflict) ──
        Route::get('machines/by-work-center/{workCenter}', [MachineController::class, 'byWorkCenter'])
            ->name('machines.by-work-center');
        Route::post('machines/bulk-action', [MachineController::class, 'bulkAction'])->name('machines.bulk-action');
        Route::post('machines/{machine}/link-asset', [MachineController::class, 'linkAsset'])->name('machines.link-asset');
        Route::post('machines/{machine}/unlink-asset', [MachineController::class, 'unlinkAsset'])->name('machines.unlink-asset');
        Route::resource('machines', MachineController::class)->except(['show']);
        Route::get('machines/{id}', fn($id) => redirect()->route('production.mes.machines.show', $id))->name('machines.show');

        // ── Plant Maintenance ──────────────────────────────────────────────────
        Route::prefix('maintenance')->as('maintenance.')->group(function (): void {
            Route::get('dashboard', [MaintenanceDashboardController::class, 'index'])->name('dashboard');

            // PM Schedules
            Route::post('schedules/generate-work-orders', [PmScheduleController::class, 'generateWorkOrders'])->name('schedules.generate-work-orders');
            Route::resource('schedules', PmScheduleController::class)->except(['show']);

            // Breakdown reporting
            Route::post('work-orders/breakdown', [MaintenanceWorkOrderController::class, 'reportBreakdown'])->name('work-orders.breakdown');

            // Work Orders
            Route::post('work-orders/{id}/schedule', [MaintenanceWorkOrderController::class, 'schedule'])->name('work-orders.schedule');
            Route::post('work-orders/{id}/assignments', [MaintenanceWorkOrderController::class, 'addAssignment'])->name('work-orders.add-assignment');
            Route::post('work-orders/{id}/start', [MaintenanceWorkOrderController::class, 'start'])->name('work-orders.start');
            Route::post('work-orders/{id}/complete', [MaintenanceWorkOrderController::class, 'complete'])->name('work-orders.complete');
            Route::post('work-orders/{id}/cancel', [MaintenanceWorkOrderController::class, 'cancel'])->name('work-orders.cancel');
            Route::post('work-orders/{id}/spares', [MaintenanceWorkOrderController::class, 'addSpare'])->name('work-orders.add-spare');
            Route::post('work-orders/{id}/logs', [MaintenanceWorkOrderController::class, 'storeDowntimeLog'])->name('work-orders.store-downtime-log');
            Route::post('work-orders/spares/{spareId}/issue', [MaintenanceWorkOrderController::class, 'issueSpare'])->name('work-orders.issue-spare');
            Route::resource('work-orders', MaintenanceWorkOrderController::class);
        });

        // ── DCS / SCADA data (VCI PDF 6.3): hourly sheet, gaps, alarms, totalizers, PRD-04 reconciliation ──
        Route::prefix('dcs')->as('dcs.')->group(function (): void {
            $dcs = \App\Domains\Production\Controllers\DcsController::class;
            $tag = \App\Domains\Production\Controllers\DcsTagController::class;

            Route::get('/', [$dcs, 'index'])->name('index');
            Route::get('readings/create', [$dcs, 'create'])->name('readings.create');
            Route::post('readings', [$dcs, 'store'])->name('readings.store');
            Route::post('readings/substitute', [$dcs, 'substitute'])->name('readings.substitute');
            Route::post('readings/approve', [$dcs, 'approve'])->name('readings.approve');

            Route::get('alarms', [$dcs, 'alarms'])->name('alarms.index');
            Route::post('alarms', [$dcs, 'storeAlarm'])->name('alarms.store');
            Route::post('alarms/{id}/acknowledge', [$dcs, 'acknowledgeAlarm'])->name('alarms.acknowledge');

            Route::get('reconciliation', [$dcs, 'reconciliation'])->name('reconciliation');
            Route::post('totalizers', [$dcs, 'storeTotalizer'])->name('totalizers.store');
            Route::delete('totalizers/{id}', [$dcs, 'destroyTotalizer'])->name('totalizers.destroy');
            Route::get('summary', [$dcs, 'summary'])->name('summary');

            Route::resource('tags', $tag)->except(['show', 'destroy']);
        });

        // ── Joint-product production runs (VCI PDF 6.1, 6.2, 6.5, S14): one input, several outputs ──
        Route::prefix('joint-runs')->as('joint.')->group(function (): void {
            $joint = \App\Domains\Production\Controllers\JointRunController::class;

            Route::get('/', [$joint, 'index'])->name('index');
            Route::get('create', [$joint, 'create'])->name('create');
            Route::post('/', [$joint, 'store'])->name('store');
            Route::get('{id}', [$joint, 'show'])->whereNumber('id')->name('show');
            Route::post('{id}/charge', [$joint, 'charge'])->whereNumber('id')->name('charge');
            Route::post('logs/{logId}/output', [$joint, 'output'])->whereNumber('logId')->name('output');
            Route::post('{id}/close', [$joint, 'close'])->whereNumber('id')->name('close');
            Route::post('{id}/variance', [$joint, 'variance'])->whereNumber('id')->name('variance');
        });

        // ── Laboratory QC (VCI PDF 6.4): samples, results, Certificates of Analysis ──
        Route::prefix('lab')->as('lab.')->group(function (): void {
            $lab = \App\Domains\Production\Controllers\LabQcController::class;

            Route::get('samples', [$lab, 'index'])->name('index');
            Route::post('samples', [$lab, 'store'])->name('store');
            Route::get('samples/{id}', [$lab, 'show'])->whereNumber('id')->name('show');
            Route::post('samples/{id}/results', [$lab, 'results'])->whereNumber('id')->name('results');
            Route::post('samples/{id}/coa', [$lab, 'issueCoa'])->whereNumber('id')->name('coa.issue');
            Route::get('coas', [$lab, 'coas'])->name('coas.index');
            Route::get('coas/{id}', [$lab, 'coa'])->whereNumber('id')->name('coas.show');
        });

        // ── Routing ───────────────────────────────────────────────────────────
        Route::post('routing/{routing}/submit', [RoutingController::class, 'submitApproval'])->name('routing.submit');
        Route::post('routing/{routing}/approve', [RoutingController::class, 'approve'])->name('routing.approve');
        Route::post('routing/{routing}/reject', [RoutingController::class, 'reject'])->name('routing.reject');
        Route::post('routing/{routing}/cancel', [RoutingController::class, 'cancel'])->name('routing.cancel');
        Route::post('routing/{routing}/retire', [RoutingController::class, 'retire'])->name('routing.retire'); // RT-IMPL-02
        Route::post('routing/{routing}/duplicate', [RoutingController::class, 'duplicateVersion'])->name('routing.duplicate');
        Route::get('routing/{routing}/operations', [RoutingController::class, 'getOperationsForAjax'])->name('routing.operations');
        Route::post('routing/bulk-action', [RoutingController::class, 'bulkAction'])->name('routing.bulk-action');
        Route::resource('routing', RoutingController::class);

        // ── Production Planning ───────────────────────────────────────────────
        Route::post('plans/{plan}/submit', [ProductionPlanController::class, 'submitApproval'])->name('plans.submit');
        Route::post('plans/{plan}/approve', [ProductionPlanController::class, 'approve'])->name('plans.approve');
        Route::post('plans/{plan}/reject', [ProductionPlanController::class, 'reject'])->name('plans.reject');
        Route::post('plans/{plan}/release', [ProductionPlanController::class, 'release'])->name('plans.release');
        Route::post('plans/{plan}/complete', [ProductionPlanController::class, 'complete'])->name('plans.complete');
        Route::post('plans/{plan}/close', [ProductionPlanController::class, 'close'])->name('plans.close');
        Route::post('plans/{plan}/cancel', [ProductionPlanController::class, 'cancel'])->name('plans.cancel');
        Route::post('plans/{plan}/run-mrp', [ProductionPlanController::class, 'runMrp'])->name('plans.run-mrp');
        Route::get('plans/ajax-engineering-options', [ProductionPlanController::class, 'getEngineeringOptions'])->name('plans.engineering-options');
        Route::get('plans/ajax-bom-explosion', [ProductionPlanController::class, 'getBomExplosion'])->name('plans.bom-explosion');
        Route::resource('plans', ProductionPlanController::class);

        // ── Production Orders ─────────────────────────────────────────────────
        Route::post('plans/{plan}/create-order', [ProductionOrderController::class, 'createFromPlan'])->name('plans.create-order');
        Route::get('orders/ajax-engineering-status', [ProductionOrderController::class, 'getEngineeringStatus'])->name('orders.engineering-status'); // PO-IMPL-05
        Route::post('orders/bulk-action', [ProductionOrderController::class, 'bulkAction'])->name('orders.bulk-action');
        // SF-6: "Raise PR / PO" for one outsourced operation (follows Subcontract Settings)
        Route::post('orders/{order}/generate-subcontract-pr/{operation}', [ProductionOrderController::class, 'generateSubcontractPr'])->name('orders.generate-subcontract-pr');
        Route::post('orders/{order}/release', [ProductionOrderController::class, 'release'])->name('orders.release');
        Route::post('orders/{order}/issue', [ProductionOrderController::class, 'issueMaterial'])->name('orders.issue');
        Route::post('orders/{order}/return', [ProductionOrderController::class, 'returnMaterial'])->name('orders.return');
        Route::post('orders/{order}/allocate-remnant', [ProductionOrderController::class, 'allocateRemnant'])->name('orders.allocate-remnant');
        Route::post('orders/{order}/release-remnant-allocation/{allocation}', [ProductionOrderController::class, 'releaseRemnantAllocation'])->name('orders.release-remnant-allocation');
        Route::post('orders/{order}/consume-remnant/{allocation}', [ProductionOrderController::class, 'consumeRemnantAllocation'])->name('orders.consume-remnant');
        Route::post('orders/{order}/log-progress', [ProductionOrderController::class, 'logProgress'])->name('orders.log-progress');
        // QU-05: no direct scrap / rework on the order page — faulty units are decided on their NCR
        Route::post('orders/{order}/receive-fg', [ProductionOrderController::class, 'receiveFg'])->name('orders.receive-fg');
        Route::post('orders/{order}/complete', [ProductionOrderController::class, 'complete'])->name('orders.complete');
        Route::post('orders/{order}/close', [ProductionOrderController::class, 'close'])->name('orders.close');
        Route::post('orders/{order}/cancel', [ProductionOrderController::class, 'cancel'])->name('orders.cancel');
        Route::post('orders/{order}/request-additional-material', [ProductionOrderController::class, 'requestAdditionalMaterial'])->name('orders.request-additional-material');
        Route::post('orders/{order}/send-material-request', [ProductionOrderController::class, 'sendMaterialRequest'])->name('orders.send-material-request'); // UR-11
        Route::post('orders/{order}/sub-assembly/merge', [ProductionOrderController::class, 'mergeSubAssembly'])->name('orders.sub-assembly.merge');       // UR-10
        Route::post('orders/{order}/sub-assembly/split', [ProductionOrderController::class, 'splitSubAssembly'])->name('orders.sub-assembly.split');       // UR-10
        Route::post('orders/{order}/cost-adjustments', [\App\Domains\Production\Controllers\ProductionCostAdjustmentController::class, 'store'])->name('orders.cost-adjustments.store');
        Route::put('cost-adjustments/{adjustment}', [\App\Domains\Production\Controllers\ProductionCostAdjustmentController::class, 'update'])->name('cost-adjustments.update');
        Route::delete('cost-adjustments/{adjustment}', [\App\Domains\Production\Controllers\ProductionCostAdjustmentController::class, 'destroy'])->name('cost-adjustments.destroy');
        Route::get('cost-adjustments/{adjustment}/download', [\App\Domains\Production\Controllers\ProductionCostAdjustmentController::class, 'downloadAttachment'])->name('cost-adjustments.download');
        Route::resource('orders', ProductionOrderController::class);

        // ── Work-in-Progress (WIP) Management ───────────────────────────────
        Route::get('wip/orders/{order}/work-centers/{workCenter}/batches', [WipController::class, 'getWorkCenterBatches'])->name('wip.order-work-center-batches');
        Route::post('wip/{wip}/transfer', [WipController::class, 'transfer'])->name('wip.transfer');
        Route::post('wip/{wip}/adjust', [WipController::class, 'adjust'])->name('wip.adjust');
        Route::post('wip/{wip}/convert', [WipController::class, 'convertToFg'])->name('wip.convert');
        Route::post('wip/orders/{order}/convert-fg', [WipController::class, 'convertOrderToFg'])->name('wip.convert-order');
        Route::post('wip/orders/{order}/final-qc', [WipController::class, 'finalQc'])->name('wip.final-qc'); // QR-18
        Route::get('wip', [WipController::class, 'index'])->name('wip.index');
        Route::get('wip/{wip}', [WipController::class, 'show'])->name('wip.show');

        // ── Production Scheduling ─────────────────────────────────────────────
        // Static named routes must be registered before the resource to avoid conflicts
        Route::get('schedules/calendar', [ProductionScheduleController::class, 'calendarView'])->name('schedules.calendar');
        Route::get('schedules/work-center-view', [ProductionScheduleController::class, 'workCenterView'])->name('schedules.work-center-view');
        Route::get('schedules/dispatch-board', [ProductionScheduleController::class, 'dispatchBoardView'])->name('schedules.dispatch-board');
        Route::get('schedules/dispatch-board/data', [ProductionScheduleController::class, 'dispatchBoardData'])->name('schedules.dispatch-board.data');
        Route::get('schedules/{schedule}/change-history', [ProductionScheduleController::class, 'changeHistory'])->name('schedules.change-history');
        Route::get('schedules/{schedule}/pre-release-check', [ProductionScheduleController::class, 'preReleaseCheck'])->name('schedules.pre-release-check');
        Route::post('schedules/operations/{operation}/adjust', [ProductionScheduleController::class, 'adjustOperation'])->name('schedules.operations.adjust');
        Route::post('schedules/operations/{operation}/toggle-lock', [ProductionScheduleController::class, 'toggleLock'])->name('schedules.operations.toggle-lock');
        Route::post('schedules/capacity-leveling/preview', [ProductionScheduleController::class, 'previewCapacityLeveling'])->name('schedules.capacity-leveling.preview');
        Route::post('schedules/capacity-leveling/apply', [ProductionScheduleController::class, 'applyCapacityLeveling'])->name('schedules.capacity-leveling.apply');
        Route::get('schedules/scenarios', [ProductionScheduleController::class, 'scenariosIndex'])->name('schedules.scenarios.index');
        Route::post('schedules/scenarios', [ProductionScheduleController::class, 'storeScenario'])->name('schedules.scenarios.store');
        Route::post('schedules/scenarios/{scenario}/recalculate', [ProductionScheduleController::class, 'recalculateScenario'])->name('schedules.scenarios.recalculate');
        Route::post('schedules/scenarios/{scenario}/level-capacity', [ProductionScheduleController::class, 'levelScenarioCapacity'])->name('schedules.scenarios.level-capacity');
        Route::get('schedules/scenarios/{scenario}/compare', [ProductionScheduleController::class, 'compareScenario'])->name('schedules.scenarios.compare');
        Route::post('schedules/scenarios/{scenario}/promote', [ProductionScheduleController::class, 'promoteScenario'])->name('schedules.scenarios.promote');
        Route::post('schedules/scenarios/{scenario}/discard', [ProductionScheduleController::class, 'discardScenario'])->name('schedules.scenarios.discard');
        Route::post('schedules/{schedule}/release', [ProductionScheduleController::class, 'release'])->name('schedules.release');
        Route::post('schedules/{schedule}/cancel', [ProductionScheduleController::class, 'cancel'])->name('schedules.cancel');
        Route::post('schedules/{schedule}/reschedule-start', [ProductionScheduleController::class, 'rescheduleStart'])->name('schedules.reschedule-start');
        Route::resource('schedules', ProductionScheduleController::class)->except(['edit', 'update']);

        // ── Capacity Planning ──────────────────────────────────────────────────
        Route::get('capacity', [CapacityController::class, 'index'])->name('capacity.index');
        Route::post('capacity/{id}/reschedule', [CapacityController::class, 'reschedule'])->name('capacity.reschedule');
        Route::get('capacity/{id}/suggest', [CapacityController::class, 'suggest'])->name('capacity.suggest');

        // ── Shifts & Calendars ────────────────────────────────────────────────
        Route::resource('shifts', ShiftController::class)->except(['show']);
        Route::resource('calendars', CalendarController::class)->except(['show']);
        Route::post('calendars/{calendar}/holidays', [CalendarController::class, 'storeHoliday'])->name('calendars.holidays.store');
        Route::put('calendars/{calendar}/holidays/{holiday}', [CalendarController::class, 'updateHoliday'])->name('calendars.holidays.update');
        Route::delete('calendars/{calendar}/holidays/{holiday}', [CalendarController::class, 'destroyHoliday'])->name('calendars.holidays.destroy');

        // ── Quality Plans & Operator Skills ───────────────────────────────────
        // QR-07 / QR-12 / QR-16: lifecycle actions, View screen and the routing QC modal data
        Route::post('quality-plans/{quality_plan}/submit', [QualityPlanController::class, 'submit'])->name('quality-plans.submit');
        Route::post('quality-plans/{quality_plan}/approve', [QualityPlanController::class, 'approve'])->name('quality-plans.approve');
        Route::post('quality-plans/{quality_plan}/reject', [QualityPlanController::class, 'reject'])->name('quality-plans.reject');
        Route::post('quality-plans/{quality_plan}/retire', [QualityPlanController::class, 'retire'])->name('quality-plans.retire');
        Route::resource('quality-plans', QualityPlanController::class);
        Route::resource('operator-skills', OperatorSkillController::class)->except(['show']);

        // ── MES / Shop Floor ──────────────────────────────────────────────────
        Route::get('mes', [MesController::class, 'dashboard'])->name('mes.dashboard');

        // Keep the concrete downtime endpoint ahead of the generic operation route so
        // /production/mes/downtime/start resolves to DowntimeController instead of MesController.
        Route::post('mes/downtime/start', [DowntimeController::class, 'start'])->name('mes.downtime.start');
        Route::post('mes/{op}/start', [MesController::class, 'start'])->name('mes.start');
        Route::post('mes/{op}/pause', [MesController::class, 'pause'])->name('mes.pause');
        Route::post('mes/{op}/resume', [MesController::class, 'resume'])->name('mes.resume');
        Route::post('mes/{op}/complete', [MesController::class, 'complete'])->name('mes.complete');
        Route::post('mes/{op}/log-progress', [MesController::class, 'logProgress'])->name('mes.log-progress');
        Route::post('mes/{op}/hold', [MesController::class, 'hold'])->name('mes.hold');
        Route::post('mes/{op}/cancel', [MesController::class, 'cancel'])->name('mes.cancel');
        Route::post('mes/{op}/andon-alert', [MesController::class, 'reportAndonAlert'])->name('mes.andon-alert');

        Route::post('mes/{op}/scrap', [MesController::class, 'recordOperationalScrap'])->name('mes.scrap');
        // SF-6: "Raise PR / PO" for an outsourced operation from the MES floor (order-operation id)
        Route::post('mes/subcontract/{orderOp}/procure', [MesController::class, 'raiseSubcontractPurchasing'])->name('mes.subcontract-procure');
        // QU-05: the MES Rework / Scrap popup is gone — the row opens the NCR page, where the units are decided
        Route::post('mes/{op}/remnant', [MesController::class, 'saveRemnant'])->name('mes.remnant');
        Route::post('mes/{op}/return-material', [MesController::class, 'returnUnusedMaterial'])->name('mes.return-material');

        // ── Advanced MES Refinements ───────────────────────────────────────────
        // Touch Operator Dashboard and My Operations
        Route::get('mes/operator', [MesController::class, 'operatorDashboard'])->name('mes.operator.dashboard');
        Route::get('mes/operator/my-operations', [MesController::class, 'myOperations'])->name('mes.operator.my-operations');
        Route::get('mes/operator/operations/{op}', [MesController::class, 'operationExecution'])->name('mes.operator.execution');

        // Operator Assignments
        Route::post('mes/assignments', [OperatorAssignmentController::class, 'assign'])->name('mes.assignments.assign');
        Route::post('mes/assignments/{assignment}/reassign', [OperatorAssignmentController::class, 'reassign'])->name('mes.assignments.reassign');
        Route::post('mes/assignments/{assignment}/accept', [OperatorAssignmentController::class, 'accept'])->name('mes.assignments.accept');
        Route::post('mes/assignments/{assignment}/reject', [OperatorAssignmentController::class, 'reject'])->name('mes.assignments.reject');

        // Batch Management
        Route::post('mes/batches', [BatchProductionController::class, 'create'])->name('mes.batches.create');
        Route::post('mes/batches/split', [BatchProductionController::class, 'split'])->name('mes.batches.split');
        Route::post('mes/batches/merge', [BatchProductionController::class, 'merge'])->name('mes.batches.merge');

        // Serial Numbers
        Route::post('mes/serials/generate', [SerialNumberController::class, 'generate'])->name('mes.serials.generate');
        Route::post('mes/serials/manual-assign', [SerialNumberController::class, 'manualAssign'])->name('mes.serials.manual-assign');

        // Lot Traceability
        Route::get('mes/traceability', [LotTraceabilityController::class, 'index'])->name('mes.traceability.index');
        Route::get('mes/traceability/search', [LotTraceabilityController::class, 'search'])->name('mes.traceability.search');
        Route::get('mes/traceability/export-csv', [LotTraceabilityController::class, 'exportCsv'])->name('mes.traceability.export-csv');

        // Barcode / QR Scanning
        Route::get('mes/scanner', [ScannerController::class, 'index'])->name('mes.scanner.index');
        Route::post('mes/scanner/scan', [ScannerController::class, 'scan'])->name('mes.scanner.scan');
        Route::get('mes/scan-logs/export', [ScanLogController::class, 'export'])->name('scan-logs.export');
        Route::get('mes/scan-logs/{id}', [ScanLogController::class, 'show'])->name('scan-logs.show');
        Route::get('mes/scan-logs', [ScanLogController::class, 'index'])->name('scan-logs.index');

        // ── MES Machine & Work Center Dashboards ──────────────────────────────
        Route::get('mes/machines', [MachineDashboardController::class, 'index'])->name('mes.machines.index');
        Route::get('mes/machines/{id}', [MachineDashboardController::class, 'show'])->name('mes.machines.show');
        Route::get('mes/work-centers', [WorkCenterDashboardController::class, 'index'])->name('mes.work-centers.index');
        Route::get('mes/work-centers/{id}', [WorkCenterDashboardController::class, 'show'])->name('mes.work-centers.show');

        // ── OEE Foundation routes ─────────────────────────────────────────────
        Route::post('mes/machines/override-state', [MachineStateController::class, 'overrideState'])->name('mes.machines.override-state');
        Route::post('mes/downtime/{id}/end', [DowntimeController::class, 'end'])->name('mes.downtime.end');
        Route::get('mes/timeline', [ProductionTimelineController::class, 'index'])->name('mes.timeline.index');

        // ── Phase 3 Manufacturing Intelligence ────────────────────────────────
        Route::get('intelligence/dashboard', [ManufacturingDashboardController::class, 'executiveDashboard'])->name('intelligence.dashboard');
        Route::get('intelligence/work-centers', [ManufacturingDashboardController::class, 'workCenterDashboard'])->name('intelligence.work-centers');
        Route::post('intelligence/dashboard/preferences', [ManufacturingDashboardController::class, 'savePreferences'])->name('intelligence.dashboard.preferences');
        Route::get('intelligence/andon', [AndonController::class, 'index'])->name('intelligence.andon');
        Route::get('intelligence/andon/data', [AndonController::class, 'data'])->name('intelligence.andon.data');
        Route::get('intelligence/analytics', [AnalyticsController::class, 'historical'])->name('intelligence.analytics');
        Route::get('intelligence/reports', [ReportsController::class, 'index'])->name('intelligence.reports.index');
        Route::get('intelligence/reports/{type}', [ReportsController::class, 'show'])->name('intelligence.reports.show');
        Route::get('intelligence/reports/{type}/export', [ReportsController::class, 'export'])->name('intelligence.reports.export');
        Route::get('intelligence/reports/{type}/export-excel', [ReportsController::class, 'exportExcel'])->name('intelligence.reports.export-excel');
        Route::get('intelligence/reports/{type}/export-pdf', [ReportsController::class, 'exportPdf'])->name('intelligence.reports.export-pdf');
        Route::get('intelligence/alerts', [AlertController::class, 'index'])->name('intelligence.alerts.index');
        Route::post('intelligence/alerts/evaluate', [AlertController::class, 'evaluate'])->name('intelligence.alerts.evaluate');
        Route::post('intelligence/alerts/{id}', [AlertController::class, 'update'])->name('intelligence.alerts.update');
        Route::resource('kpi-targets', KpiTargetController::class)->only(['index', 'store']);

        // ── Phase 4 Quality Management ──────────────────────────────────────
        Route::get('quality/dashboard', [QualityDashboardController::class, 'index'])->name('quality.dashboard');

        // QD: an order operation's QC is done on its inspection page (the MES board and operator screen redirect here)
        Route::get('quality/operations/{op}/inspection', [\App\Domains\Production\Controllers\OperationInspectionController::class, 'show'])->name('quality.operation-inspection.show');
        Route::post('quality/operations/{op}/inspection/add', [\App\Domains\Production\Controllers\OperationInspectionController::class, 'add'])->name('quality.operation-inspection.add');
        Route::post('quality/inspections/{inspection}/perform', [\App\Domains\Production\Controllers\OperationInspectionController::class, 'perform'])->name('quality.operation-inspection.perform');
        Route::post('quality/quick-inspection', [QualityInspectionController::class, 'operatorQuickInspection'])->name('quality.inspections.quick');
        Route::post('quality/inspections/{id}/results', [QualityInspectionController::class, 'saveResults'])->name('quality.inspections.results');
        Route::post('quality/inspections/{id}/approve', [QualityInspectionController::class, 'approve'])->name('quality.inspections.approve');
        Route::resource('quality/inspections', QualityInspectionController::class)->only(['index', 'create', 'store', 'show']);

        Route::post('quality/ncrs/{id}/disposition', [NcrController::class, 'disposition'])->name('quality.ncrs.disposition');
        Route::post('quality/ncrs/{id}/close', [NcrController::class, 'close'])->name('quality.ncrs.close');
        Route::resource('quality/ncrs', NcrController::class)->only(['index', 'create', 'store', 'show']);

        // QU-04: a CAPA is raised from an NCR with its 5 Whys and actions in one form (no separate RCA step)
        Route::post('quality/capas/{id}/close', [CapaController::class, 'close'])->name('quality.capas.close');
        Route::resource('quality/capas', CapaController::class)->only(['index', 'create', 'store', 'show']);

        Route::post('quality/rework/ops/{id}/start', [ReworkController::class, 'startOp'])->name('quality.rework.ops.start');
        Route::post('quality/rework/ops/{id}/complete', [ReworkController::class, 'completeOp'])->name('quality.rework.ops.complete');
        Route::post('quality/rework/{id}/fail', [ReworkController::class, 'fail'])->name('quality.rework.fail');
        Route::post('quality/rework/{id}/request-material', [ReworkController::class, 'requestMaterial'])->name('quality.rework.request-material');
        Route::post('quality/rework/{id}/issue-material', [ReworkController::class, 'issueMaterial'])->name('quality.rework.issue-material');
        Route::get('quality/rework/{id}', [ReworkController::class, 'show'])->name('quality.rework.show');
        Route::resource('quality/rework', ReworkController::class)->only(['index', 'show']);

        // QU-05: Quality → Scrap lists the scrap decided on NCRs (no manual entry, no approval step — Q-3)
        Route::resource('quality/scrap', ScrapController::class)->only(['index']);

        // QU-06: deviation waivers per QC plan — draft (edit / delete) → finalized with the e-signature; delete only while unused
        Route::post('quality/deviations/{id}/approve', [DeviationController::class, 'approve'])->name('quality.deviations.approve');
        Route::put('quality/deviations/{id}', [DeviationController::class, 'update'])->name('quality.deviations.update');
        Route::delete('quality/deviations/{id}', [DeviationController::class, 'destroy'])->name('quality.deviations.destroy');
        Route::resource('quality/deviations', DeviationController::class)->only(['index', 'store']);

        // ── Label Printing (Printable HTML — no PDF package required) ───────────────
        Route::get('labels/orders/{id}', [LabelController::class, 'printOrder'])->name('labels.orders.print');
        Route::get('labels/batches/{id}', [LabelController::class, 'printBatch'])->name('labels.batches.print');
        Route::get('labels/serials/{id}', [LabelController::class, 'printSerial'])->name('labels.serials.print');
        Route::get('labels/products/{id}/sku', [LabelController::class, 'printProductSku'])->name('labels.products.sku');

        // ── Engineering Change Management (ECO) ──────────────────────────────
        Route::post('ecos/boms/{bom}/approve', [\App\Domains\Production\Controllers\ProductionEcoController::class, 'approveBom'])->name('ecos.boms.approve');
        Route::post('ecos/boms/{bom}/reject', [\App\Domains\Production\Controllers\ProductionEcoController::class, 'rejectBom'])->name('ecos.boms.reject');
        Route::post('ecos/routings/{routing}/approve', [\App\Domains\Production\Controllers\ProductionEcoController::class, 'approveRouting'])->name('ecos.routings.approve');
        Route::post('ecos/routings/{routing}/reject', [\App\Domains\Production\Controllers\ProductionEcoController::class, 'rejectRouting'])->name('ecos.routings.reject');
        Route::post('ecos/{eco}/complete', [\App\Domains\Production\Controllers\ProductionEcoController::class, 'complete'])->name('ecos.complete');
        Route::post('ecos/{eco}/close', [\App\Domains\Production\Controllers\ProductionEcoController::class, 'complete'])->name('ecos.close');
        Route::post('ecos/{eco}/cancel', [\App\Domains\Production\Controllers\ProductionEcoController::class, 'cancel'])->name('ecos.cancel');
        Route::post('ecos/{eco}/notify', [\App\Domains\Production\Controllers\ProductionEcoController::class, 'notify'])->name('ecos.notify');
        Route::resource('ecos', \App\Domains\Production\Controllers\ProductionEcoController::class);

        // ── Planning Exceptions & At-Risk Orders ────────────────────────────────
        Route::get('planning-exceptions', [\App\Domains\Production\Controllers\PlanningExceptionController::class, 'index'])->name('planning-exceptions.index');
        Route::get('planning-exceptions/{order}', [\App\Domains\Production\Controllers\PlanningExceptionController::class, 'show'])->name('planning-exceptions.show');
        Route::get('orders/{order}/risk-analysis', [\App\Domains\Production\Controllers\PlanningExceptionController::class, 'show'])->name('orders.risk-analysis');
    });

// Fallback / legacy alias routes without 'production/' prefix to protect against any cached clients
Route::put('manual-productions/{batch}', [SectionManualProductionController::class, 'update']);
Route::patch('manual-productions/{batch}/toggle-status', [SectionManualProductionController::class, 'toggleStatus']);
Route::delete('manual-productions/{batch}', [SectionManualProductionController::class, 'destroy']);

