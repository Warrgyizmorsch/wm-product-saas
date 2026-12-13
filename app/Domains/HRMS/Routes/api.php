<?php

use App\Domains\HRMS\Controllers\Api\OrgApiController;
use Illuminate\Support\Facades\Route;

// Organization Structure REST API Routes
Route::prefix('api/hrms/org')
    ->middleware(['auth:sanctum', 'throttle:60,1'])
    ->name('api.hrms.org.')
    ->group(function () {
        Route::get('/summary', [OrgApiController::class, 'summary'])->name('summary');

        Route::get('/companies', [OrgApiController::class, 'indexCompanies'])->name('companies.index');
        Route::post('/companies', [OrgApiController::class, 'storeCompany'])->name('companies.store');
        Route::get('/companies/{company}', [OrgApiController::class, 'showCompany'])->name('companies.show');
        Route::put('/companies/{company}', [OrgApiController::class, 'updateCompany'])->name('companies.update');
        Route::delete('/companies/{company}', [OrgApiController::class, 'destroyCompany'])->name('companies.destroy');

        Route::get('/business-units', [OrgApiController::class, 'indexBusinessUnits'])->name('business-units.index');
        Route::post('/business-units', [OrgApiController::class, 'storeBusinessUnit'])->name('business-units.store');
        Route::get('/business-units/{businessUnit}', [OrgApiController::class, 'showBusinessUnit'])->name('business-units.show');
        Route::put('/business-units/{businessUnit}', [OrgApiController::class, 'updateBusinessUnit'])->name('business-units.update');
        Route::delete('/business-units/{businessUnit}', [OrgApiController::class, 'destroyBusinessUnit'])->name('business-units.destroy');

        Route::get('/branches', [OrgApiController::class, 'indexBranches'])->name('branches.index');
        Route::post('/branches', [OrgApiController::class, 'storeBranch'])->name('branches.store');
        Route::get('/branches/{branch}', [OrgApiController::class, 'showBranch'])->name('branches.show');
        Route::put('/branches/{branch}', [OrgApiController::class, 'updateBranch'])->name('branches.update');
        Route::delete('/branches/{branch}', [OrgApiController::class, 'destroyBranch'])->name('branches.destroy');

        Route::get('/departments', [OrgApiController::class, 'indexDepartments'])->name('departments.index');
        Route::post('/departments', [OrgApiController::class, 'storeDepartment'])->name('departments.store');
        Route::get('/departments/{department}', [OrgApiController::class, 'showDepartment'])->name('departments.show');
        Route::put('/departments/{department}', [OrgApiController::class, 'updateDepartment'])->name('departments.update');
        Route::delete('/departments/{department}', [OrgApiController::class, 'destroyDepartment'])->name('departments.destroy');

        Route::get('/designations', [OrgApiController::class, 'indexDesignations'])->name('designations.index');
        Route::post('/designations', [OrgApiController::class, 'storeDesignation'])->name('designations.store');
        Route::get('/designations/{designation}', [OrgApiController::class, 'showDesignation'])->name('designations.show');
        Route::put('/designations/{designation}', [OrgApiController::class, 'updateDesignation'])->name('designations.update');
        Route::delete('/designations/{designation}', [OrgApiController::class, 'destroyDesignation'])->name('designations.destroy');
    });
