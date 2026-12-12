<?php

use App\Domains\StockCorrection\Controllers\StockCorrectionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Stock Correction Web Routes (P2-04)
|--------------------------------------------------------------------------
*/

Route::prefix('stock-corrections')
    ->as('stock-corrections.')
    ->group(function (): void {
        Route::get('/', [StockCorrectionController::class, 'index'])->name('index');
        Route::get('create', [StockCorrectionController::class, 'create'])->name('create');
        Route::post('/', [StockCorrectionController::class, 'store'])->name('store');
        Route::get('{correction}', [StockCorrectionController::class, 'show'])->whereNumber('correction')->name('show');
        Route::get('{correction}/edit', [StockCorrectionController::class, 'edit'])->whereNumber('correction')->name('edit');
        Route::put('{correction}', [StockCorrectionController::class, 'update'])->whereNumber('correction')->name('update');
        Route::post('{correction}/submit', [StockCorrectionController::class, 'submit'])->name('submit');
        Route::post('{correction}/approve', [StockCorrectionController::class, 'approve'])->name('approve');
        Route::post('{correction}/reject', [StockCorrectionController::class, 'reject'])->name('reject');
        Route::post('{correction}/cancel', [StockCorrectionController::class, 'cancel'])->name('cancel');
        Route::post('{correction}/qc/{stage}', [StockCorrectionController::class, 'qc'])->whereIn('stage', ['before', 'after'])->name('qc');
        Route::post('{correction}/process/start', [StockCorrectionController::class, 'processStart'])->name('process.start');
        Route::post('{correction}/process/log', [StockCorrectionController::class, 'processLog'])->name('process.log');
        Route::post('{correction}/process/finish', [StockCorrectionController::class, 'processFinish'])->name('process.finish');
        Route::post('{correction}/complete', [StockCorrectionController::class, 'complete'])->name('complete');
        Route::post('{correction}/scrap', [StockCorrectionController::class, 'scrap'])->name('scrap');
    });
