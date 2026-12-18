<?php

use Illuminate\Support\Facades\Route;
use App\Domains\Purchase\Controllers\PurchaseAdvancePaymentController;
use App\Domains\Purchase\Controllers\VendorBillController;
use App\Domains\Purchase\Controllers\VendorPaymentController;
use App\Domains\Purchase\Controllers\PurchaseReturnController;

use App\Domains\Purchase\Controllers\LandedCostController;

Route::prefix('purchase')
    ->as('purchase.')
    ->group(function (): void {
        Route::get('landed-costs/get-bill-items', [LandedCostController::class, 'getBillItems'])->name('landed-costs.get-bill-items');
        Route::get('landed-costs/get-grn-items', [LandedCostController::class, 'getGrnItems'])->name('landed-costs.get-grn-items');
        Route::post('landed-costs/{landed_cost}/post', [LandedCostController::class, 'post'])->name('landed-costs.post');
        Route::resource('landed-costs', LandedCostController::class)->except(['edit', 'update']);

        Route::get('bills/export', [VendorBillController::class, 'export'])->name('bills.export');
        Route::get('bills/pending', [VendorBillController::class, 'pendingGrns'])->name('bills.pending');
        Route::get('bills/pending-freight', [VendorBillController::class, 'pendingFreight'])->name('bills.pending-freight');
        Route::get('bills/tds-preview', [VendorBillController::class, 'tdsPreview'])->name('bills.tds-preview');
        Route::get('bills/create-service', [VendorBillController::class, 'createService'])->name('bills.create-service');
        Route::post('bills/store-service', [VendorBillController::class, 'storeService'])->name('bills.store-service');
        Route::post('bills/{bill}/apply-advance', [VendorBillController::class, 'applyAdvance'])->name('bills.apply-advance');
        Route::get('bills/{bill}/pdf', [VendorBillController::class, 'downloadPdf'])->name('bills.pdf');
        Route::resource('bills', VendorBillController::class)->except(['edit']); // no edit screen exists
        Route::get('payments/export', [VendorPaymentController::class, 'export'])->name('payments.export');
        Route::get('payments/{payment}/download', [VendorPaymentController::class, 'downloadPdf'])->name('payments.download');
        Route::resource('payments', VendorPaymentController::class)->except(['edit']); // no edit screen exists
        Route::get('advances/{advance}/download', [PurchaseAdvancePaymentController::class, 'downloadPdf'])->name('advances.download');
        Route::resource('advances', PurchaseAdvancePaymentController::class);
        Route::resource('advance-payments', PurchaseAdvancePaymentController::class);

        Route::get('returns', [PurchaseReturnController::class, 'index'])->name('returns.index');
        Route::get('returns/export', [PurchaseReturnController::class, 'export'])->name('returns.export');
        Route::get('returns/create', [PurchaseReturnController::class, 'create'])->name('returns.create');
        Route::post('returns', [PurchaseReturnController::class, 'store'])->name('returns.store');
        Route::get('returns/{return}/download', [PurchaseReturnController::class, 'downloadPdf'])->name('returns.download');
        Route::get('returns/{return}', [PurchaseReturnController::class, 'show'])->name('returns.show');
        Route::post('returns/{return}/approve', [PurchaseReturnController::class, 'approve'])->name('returns.approve');

        // Vendor / Supplier Management Routes
        Route::get('vendors/export', [\App\Domains\Purchase\Controllers\VendorController::class, 'export'])->name('vendors.export');
        Route::post('vendors/quick-create', [\App\Domains\Purchase\Controllers\VendorController::class, 'quickCreate'])->name('vendors.quick-create');
        Route::post('vendors/{vendor}/toggle-status', [\App\Domains\Purchase\Controllers\VendorController::class, 'toggleStatus'])->name('vendors.toggle-status');
        Route::resource('vendors', \App\Domains\Purchase\Controllers\VendorController::class);
    });

// Top level alias /vendors resource
Route::get('vendors/export', [\App\Domains\Purchase\Controllers\VendorController::class, 'export']);
Route::resource('vendors', \App\Domains\Purchase\Controllers\VendorController::class);
