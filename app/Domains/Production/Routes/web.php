<?php

use App\Domains\Production\Controllers\MachineController;
use App\Domains\Production\Controllers\PlantProductionLogController;
use App\Domains\Production\Controllers\ProductionCostReportController;
use App\Domains\Production\Controllers\ProductionDashboardController;
use App\Domains\Production\Controllers\ProductionOrderController;
use App\Domains\Production\Controllers\ShiftController;
use Illuminate\Support\Facades\Route;

Route::prefix('production')
    ->as('production.')
    ->group(function (): void {

        // ── Main Dashboard ────────────────────────────────────────────────────
        Route::get('dashboard', [ProductionDashboardController::class, 'index'])->name('dashboard');

        // ── Production Cost Report (Batch / Log / Shift / Plant wise) ─────────
        Route::get('reports/cost', [ProductionCostReportController::class, 'index'])->name('reports.cost');

        // ── Blind Production Queue (Confirmed Sales Orders — No Rates/Prices) ──
        Route::get('orders', [ProductionOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{order}', [ProductionOrderController::class, 'show'])->name('orders.show');

        // ── Daily Plant Production Logs (Plant -> Day -> Whole Day | Per Shift) ─
        Route::get('logs/sales-order-items', [PlantProductionLogController::class, 'salesOrderItems'])->name('logs.so-items');
        Route::resource('logs', PlantProductionLogController::class);

        // ── Plants (formerly Machines) ────────────────────────────────────────
        Route::post('plants/bulk-action', [MachineController::class, 'bulkAction'])->name('plants.bulk-action');
        Route::post('plants/{plant}/link-asset', [MachineController::class, 'linkAsset'])->name('plants.link-asset');
        Route::post('plants/{plant}/unlink-asset', [MachineController::class, 'unlinkAsset'])->name('plants.unlink-asset');
        Route::resource('plants', MachineController::class);

        // Legacy machine route aliases (keep links/tests working seamlessly)
        Route::post('machines/bulk-action', [MachineController::class, 'bulkAction'])->name('machines.bulk-action');
        Route::post('machines/{machine}/link-asset', [MachineController::class, 'linkAsset'])->name('machines.link-asset');
        Route::post('machines/{machine}/unlink-asset', [MachineController::class, 'unlinkAsset'])->name('machines.unlink-asset');
        Route::resource('machines', MachineController::class);

        // ── Shifts ────────────────────────────────────────────────────────────
        Route::resource('shifts', ShiftController::class)->except(['show']);
    });
