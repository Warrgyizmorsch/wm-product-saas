<?php

use App\Domains\QC\Controllers\QcLogController;
use App\Domains\QC\Controllers\QcParameterController;
use App\Domains\QC\Controllers\QcReportController;
use Illuminate\Support\Facades\Route;

Route::prefix('qc')
    ->as('qc.')
    ->group(function (): void {
        // 1. Excel-Style QC Entry Logs
        Route::get('logs', [QcLogController::class, 'index'])->name('logs.index');
        Route::get('logs/create', [QcLogController::class, 'create'])->name('logs.create');
        Route::post('logs', [QcLogController::class, 'store'])->name('logs.store');
        Route::get('logs/{log}', [QcLogController::class, 'show'])->name('logs.show');
        Route::delete('logs/{log}', [QcLogController::class, 'destroy'])->name('logs.destroy');

        // 2. QC Parameters Master (Standalone, no QC plans)
        Route::get('parameters', [QcParameterController::class, 'index'])->name('parameters.index');
        Route::post('parameters', [QcParameterController::class, 'store'])->name('parameters.store');
        Route::put('parameters/{parameter}', [QcParameterController::class, 'update'])->name('parameters.update');
        Route::delete('parameters/{parameter}', [QcParameterController::class, 'destroy'])->name('parameters.destroy');

        // 3. QC Excel-Grid Report (Day / Shift / Batch filters, Green Pass / Red Fail)
        Route::get('reports', [QcReportController::class, 'index'])->name('reports.index');
    });
