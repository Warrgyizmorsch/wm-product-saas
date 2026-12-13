<?php

use App\Domains\HRMS\Controllers\AssetController;
use App\Domains\HRMS\Controllers\OrgController;
use Illuminate\Support\Facades\Route;

Route::prefix('hrms')
    ->as('hrms.')
    ->group(function (): void {
        // Organization Structure Management (Companies, Business Units, Branches, Departments, Designations)
        Route::prefix('org')->group(function (): void {
            Route::get('/', [OrgController::class, 'index'])->name('org.index');

            Route::get('/company/create', [OrgController::class, 'create']);
            Route::post('/company/store', [OrgController::class, 'storeCompany'])->name('company.store');
            Route::post('/company/update/{company}', [OrgController::class, 'updateCompany'])->name('company.update');
            Route::delete('/company/delete/{company}', [OrgController::class, 'destroyCompany'])->name('company.destroy');

            Route::get('/business-unit/create', [OrgController::class, 'createBusinessUnit'])->name('business-unit.create');
            Route::post('/business-unit/store', [OrgController::class, 'storeBusinessUnit'])->name('business-unit.store');
            Route::post('/business-unit/update/{businessUnit}', [OrgController::class, 'updateBusinessUnit'])->name('business-unit.update');
            Route::delete('/business-unit/delete/{businessUnit}', [OrgController::class, 'destroyBusinessUnit'])->name('business-unit.destroy');

            Route::get('/branch/create', [OrgController::class, 'createBranch'])->name('branch.create');
            Route::post('/branch/store', [OrgController::class, 'storeBranch'])->name('branch.store');
            Route::post('/branch/update/{branch}', [OrgController::class, 'updateBranch'])->name('branch.update');
            Route::delete('/branch/delete/{branch}', [OrgController::class, 'destroyBranch'])->name('branch.destroy');

            Route::get('/department/create', [OrgController::class, 'createDepartment'])->name('department.create');
            Route::post('/department/store', [OrgController::class, 'storeDepartment'])->name('department.store');
            Route::post('/department/update/{department}', [OrgController::class, 'updateDepartment'])->name('department.update');
            Route::delete('/department/delete/{department}', [OrgController::class, 'destroyDepartment'])->name('department.destroy');

            Route::get('/designation/create', [OrgController::class, 'createDesignation'])->name('designation.create');
            Route::post('/designation/store', [OrgController::class, 'storeDesignation'])->name('designation.store');
            Route::post('/designation/update/{designation}', [OrgController::class, 'updateDesignation'])->name('designation.update');
            Route::delete('/designation/delete/{designation}', [OrgController::class, 'destroyDesignation'])->name('designation.destroy');
        });

        // Asset endpoints retained for Accounting Fixed Assets import/export/deletion
        Route::prefix('assets')->group(function (): void {
            Route::post('/store', [AssetController::class, 'store'])->name('assets.store');
            Route::match(['post', 'put'], '/update/{asset}', [AssetController::class, 'update'])->name('assets.update');
            Route::delete('/delete/{asset}', [AssetController::class, 'destroy'])->name('assets.destroy');
            Route::get('/export', [AssetController::class, 'export'])->name('assets.export');
            Route::post('/import', [AssetController::class, 'import'])->name('assets.import');
            Route::get('/import/template', [AssetController::class, 'downloadTemplate'])->name('assets.import.template');

            Route::get('/categories/export', [AssetController::class, 'exportCategories'])->name('assets.categories.export');
            Route::post('/categories/import', [AssetController::class, 'importCategories'])->name('assets.categories.import');
            Route::get('/categories/import/template', [AssetController::class, 'downloadCategoriesTemplate'])->name('assets.categories.import.template');

            Route::post('/category/store', [AssetController::class, 'storeCategory'])->name('assets.category.store');
            Route::match(['post', 'put'], '/category/update/{assetCategory}', [AssetController::class, 'updateCategory'])->name('assets.category.update');
            Route::delete('/category/delete/{assetCategory}', [AssetController::class, 'destroyCategory'])->name('assets.category.destroy');
        });
    });
