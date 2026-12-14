<?php

use App\Domains\Production\Controllers\Api\MachineApiController;
use App\Domains\Production\Controllers\Api\ShiftApiController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'production.api.secret',
    'tenant',
    'auth:sanctum',
    'production.api.tenant',
    'throttle:production-api',
])->group(function () {
    Route::prefix('plants')->group(function () {
        Route::get('/', [MachineApiController::class, 'index'])->name('api.v1.production.plants.index');
        Route::get('/{machine}', [MachineApiController::class, 'show'])->name('api.v1.production.plants.show');
        Route::post('/', [MachineApiController::class, 'store'])->middleware('throttle:production-api-write')->name('api.v1.production.plants.store');
        Route::put('/{machine}', [MachineApiController::class, 'update'])->middleware('throttle:production-api-write')->name('api.v1.production.plants.update');
    });

    Route::prefix('machines')->group(function () {
        Route::get('/', [MachineApiController::class, 'index'])->name('api.v1.production.machines.index');
        Route::get('/{machine}', [MachineApiController::class, 'show'])->name('api.v1.production.machines.show');
        Route::post('/', [MachineApiController::class, 'store'])->middleware('throttle:production-api-write')->name('api.v1.production.machines.store');
        Route::put('/{machine}', [MachineApiController::class, 'update'])->middleware('throttle:production-api-write')->name('api.v1.production.machines.update');
    });

    Route::prefix('shifts')->group(function () {
        Route::get('/', [ShiftApiController::class, 'index'])->name('api.v1.production.shifts.index');
        Route::post('/', [ShiftApiController::class, 'store'])->middleware('throttle:production-api-write')->name('api.v1.production.shifts.store');
        Route::put('/{shift}', [ShiftApiController::class, 'update'])->middleware('throttle:production-api-write')->name('api.v1.production.shifts.update');
        Route::delete('/{shift}', [ShiftApiController::class, 'destroy'])->middleware('throttle:production-api-write')->name('api.v1.production.shifts.destroy');
    });
});
