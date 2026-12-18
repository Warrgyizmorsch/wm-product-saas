<?php

use Illuminate\Support\Facades\Route;
use App\Domains\Purchase\Controllers\Api\VendorApiController;
use App\Domains\Purchase\Controllers\Api\LandedCostApiController;
use App\Domains\Purchase\Controllers\Api\VendorBillApiController;
use App\Domains\Purchase\Controllers\Api\VendorPaymentApiController;
use App\Domains\Purchase\Controllers\Api\PurchaseAdvancePaymentApiController;
use App\Domains\Purchase\Controllers\Api\PurchaseReturnApiController;

/*
|--------------------------------------------------------------------------
| Purchase Domain REST API Kit Routes
|--------------------------------------------------------------------------
| Base Prefix: /api/purchase
| Protected by: auth:sanctum, company, branch
|--------------------------------------------------------------------------
*/

Route::prefix('api/purchase')->name('api.purchase.')->group(function () {

    // Vendor APIs
    Route::prefix('vendors')->name('vendors.')->group(function () {
        Route::get('/meta', [VendorApiController::class, 'meta'])->name('meta');
        Route::get('/export', [VendorApiController::class, 'export'])->name('export');
        Route::post('/quick-create', [VendorApiController::class, 'quickCreate'])->name('quick-create');
        Route::get('/', [VendorApiController::class, 'index'])->name('index');
        Route::post('/', [VendorApiController::class, 'store'])->name('store');
        Route::get('/{id}', [VendorApiController::class, 'show'])->name('show');
        Route::match(['put', 'patch'], '/{id}', [VendorApiController::class, 'update'])->name('update');
        Route::delete('/{id}', [VendorApiController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/toggle-status', [VendorApiController::class, 'toggleStatus'])->name('toggle-status');
    });

    // Landed Cost Voucher APIs
    Route::prefix('landed-costs')->name('landed-costs.')->group(function () {
        Route::get('/get-bill-items', [LandedCostApiController::class, 'getBillItems'])->name('get-bill-items');
        Route::get('/get-grn-items', [LandedCostApiController::class, 'getGrnItems'])->name('get-grn-items');
        Route::get('/', [LandedCostApiController::class, 'index'])->name('index');
        Route::post('/', [LandedCostApiController::class, 'store'])->name('store');
        Route::get('/{id}', [LandedCostApiController::class, 'show'])->name('show');
        Route::post('/{id}/post', [LandedCostApiController::class, 'post'])->name('post');
        Route::delete('/{id}', [LandedCostApiController::class, 'destroy'])->name('destroy');
    });

    // Vendor Bill APIs
    Route::prefix('bills')->name('bills.')->group(function () {
        Route::get('/meta', [VendorBillApiController::class, 'meta'])->name('meta');
        Route::get('/export', [VendorBillApiController::class, 'export'])->name('export');
        Route::get('/pending', [VendorBillApiController::class, 'pendingGrns'])->name('pending');
        Route::get('/pending-freight', [VendorBillApiController::class, 'pendingFreight'])->name('pending-freight');
        Route::post('/store-service', [VendorBillApiController::class, 'storeService'])->name('store-service');
        Route::get('/', [VendorBillApiController::class, 'index'])->name('index');
        Route::post('/', [VendorBillApiController::class, 'store'])->name('store');
        Route::get('/{id}', [VendorBillApiController::class, 'show'])->name('show');
        Route::get('/{id}/download-pdf', [VendorBillApiController::class, 'downloadPdf'])->name('download-pdf');
        Route::patch('/{id}/status', [VendorBillApiController::class, 'updateStatus'])->name('status');
        Route::post('/{id}/apply-advance', [VendorBillApiController::class, 'applyAdvance'])->name('apply-advance');
        Route::delete('/{id}', [VendorBillApiController::class, 'destroy'])->name('destroy');
    });

    // Vendor Payment APIs
    Route::prefix('payments')->name('payments.')->group(function () {
        Route::get('/meta', [VendorPaymentApiController::class, 'meta'])->name('meta');
        Route::get('/export', [VendorPaymentApiController::class, 'export'])->name('export');
        Route::get('/', [VendorPaymentApiController::class, 'index'])->name('index');
        Route::post('/', [VendorPaymentApiController::class, 'store'])->name('store');
        Route::get('/{id}', [VendorPaymentApiController::class, 'show'])->name('show');
        Route::delete('/{id}', [VendorPaymentApiController::class, 'destroy'])->name('destroy');
    });

    // Purchase Advance Payment APIs
    Route::prefix('advances')->name('advances.')->group(function () {
        Route::get('/meta', [PurchaseAdvancePaymentApiController::class, 'meta'])->name('meta');
        Route::get('/', [PurchaseAdvancePaymentApiController::class, 'index'])->name('index');
        Route::post('/', [PurchaseAdvancePaymentApiController::class, 'store'])->name('store');
        Route::get('/{id}', [PurchaseAdvancePaymentApiController::class, 'show'])->name('show');
    });

    // Purchase Return / Debit Note APIs
    Route::prefix('returns')->name('returns.')->group(function () {
        Route::get('/meta', [PurchaseReturnApiController::class, 'meta'])->name('meta');
        Route::get('/export', [PurchaseReturnApiController::class, 'export'])->name('export');
        Route::get('/', [PurchaseReturnApiController::class, 'index'])->name('index');
        Route::post('/', [PurchaseReturnApiController::class, 'store'])->name('store');
        Route::get('/{id}', [PurchaseReturnApiController::class, 'show'])->name('show');
        Route::post('/{id}/approve', [PurchaseReturnApiController::class, 'approve'])->name('approve');
    });

});
