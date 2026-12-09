<?php

use Illuminate\Support\Facades\Route;
use App\Domains\Inventory\Controllers\ProductController;
use App\Domains\Inventory\Controllers\UomController;
use App\Domains\Inventory\Controllers\WarehouseController;
use App\Domains\Inventory\Controllers\TankController;
use App\Domains\Inventory\Controllers\SerialNumberController;
use App\Domains\Inventory\Controllers\BatchController;
use App\Domains\Inventory\Controllers\StockTransferController;
use App\Domains\Inventory\Controllers\StockAdjustmentController;
use App\Domains\Inventory\Controllers\StockTransactionController;
use App\Domains\Inventory\Controllers\InventoryReportController;
use App\Domains\Inventory\Controllers\BarcodeController;
use App\Domains\Inventory\Controllers\StockReservationController;
use App\Domains\Sales\Controllers\MaterialRequirementController;
use App\Domains\Sales\Controllers\MaterialRequestController;
use App\Domains\Sales\Controllers\DispatchOrderController;
use App\Domains\Production\Controllers\MrpShortageController;
use App\Domains\Inventory\Controllers\SupplyChainDashboardController;
use App\Domains\Inventory\Controllers\RemnantController;
use App\Domains\Inventory\Controllers\MarketPriceController;

Route::get('supply-chain/dashboard', [SupplyChainDashboardController::class, 'index'])->name('supply-chain.dashboard');

Route::prefix('inventory')
    ->as('inventory.')
    ->group(function (): void {
        // Products
        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::get('products/create', [ProductController::class, 'create'])->name('products.create');
        Route::get('products/download-sample', [ProductController::class, 'downloadSample'])->name('products.downloadSample');
        Route::get('products/barcode-lookup', [ProductController::class, 'barcodeLookup'])->name('products.barcodeLookup');
        Route::get('products/stock-check', [ProductController::class, 'stockCheck'])->name('products.stockCheck');
        Route::get('products/available-serials', [ProductController::class, 'availableSerials'])->name('products.availableSerials');
        Route::get('products/next-serial-sequence', [ProductController::class, 'nextSerialSequence'])->name('products.nextSerialSequence');
        Route::post('products/import', [ProductController::class, 'import'])->name('products.import');
        Route::post('products/import/parse', [ProductController::class, 'parseImportFile'])->name('products.import.parse');
        Route::post('products/import/process', [ProductController::class, 'processMappedImport'])->name('products.import.process');
        Route::get('products/export', [ProductController::class, 'export'])->middleware('throttle:30,1')->name('products.export');
        Route::post('products', [ProductController::class, 'store'])->name('products.store');
        Route::get('products/{product}', [ProductController::class, 'show'])->name('products.show');
        Route::get('products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
        Route::post('products/{product}/toggle-status', [ProductController::class, 'toggleStatus'])->name('products.toggle-status');
        Route::get('products/{product}/opening-stock', [ProductController::class, 'openingStock'])->name('products.opening-stock');
        Route::post('products/{product}/opening-stock', [ProductController::class, 'saveOpeningStock'])->name('products.opening-stock.save');

        // Serial Numbers & Batches
        Route::get('serial-numbers', [SerialNumberController::class, 'index'])->name('serial-numbers.index');
        Route::get('batches/export', [BatchController::class, 'export'])->middleware('throttle:30,1')->name('batches.export');
        Route::get('batches', [BatchController::class, 'index'])->name('batches.index');

        // Warehouses
        Route::get('warehouses/export', [WarehouseController::class, 'export'])->middleware('throttle:30,1')->name('warehouses.export');
        Route::get('warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
        Route::post('warehouses', [WarehouseController::class, 'store'])->name('warehouses.store');
        Route::put('warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('warehouses.update');
        Route::delete('warehouses/{warehouse}', [WarehouseController::class, 'destroy'])->name('warehouses.destroy');

        // Tanks (inside warehouses)
        Route::get('tanks', [TankController::class, 'index'])->name('tanks.index');
        Route::post('tanks', [TankController::class, 'store'])->name('tanks.store');
        Route::get('tanks/{tank}', [TankController::class, 'show'])->name('tanks.show');
        Route::post('tanks/{tank}/dip-check', [TankController::class, 'logDipCheck'])->name('tanks.dip-check');
        Route::put('tanks/{tank}', [TankController::class, 'update'])->name('tanks.update');
        Route::delete('tanks/{tank}', [TankController::class, 'destroy'])->name('tanks.destroy');

        // Remnants / Offcuts
        Route::get('remnants', [RemnantController::class, 'index'])->name('remnants.index');
        Route::get('remnants/{remnant}', [RemnantController::class, 'show'])->name('remnants.show');
        Route::post('remnants/{remnant}/confirm', [RemnantController::class, 'confirm'])->name('remnants.confirm');
        Route::post('remnants/{remnant}/split', [RemnantController::class, 'split'])->name('remnants.split');
        Route::post('remnants/{remnant}/scrap', [RemnantController::class, 'scrap'])->name('remnants.scrap');

        // Stock Transfers
        Route::get('transfers/export', [StockTransferController::class, 'export'])->middleware('throttle:30,1')->name('transfers.export');
        Route::get('transfers', [StockTransferController::class, 'index'])->name('transfers.index');
        Route::get('transfers/create', [StockTransferController::class, 'create'])->name('transfers.create');
        Route::post('transfers', [StockTransferController::class, 'store'])->name('transfers.store');
        Route::get('transfers/{transfer}', [StockTransferController::class, 'show'])->name('transfers.show');
        Route::post('transfers/{transfer}/dispatch', [StockTransferController::class, 'dispatch'])->name('transfers.dispatch');
        Route::post('transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->name('transfers.receive');
        Route::post('transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])->name('transfers.cancel');
        Route::delete('transfers/{transfer}', [StockTransferController::class, 'destroy'])->name('transfers.destroy');

        // Stock Adjustments
        Route::get('adjustments/export', [StockAdjustmentController::class, 'export'])->middleware('throttle:30,1')->name('adjustments.export');
        Route::get('adjustments', [StockAdjustmentController::class, 'index'])->name('adjustments.index');
        Route::get('adjustments/create', [StockAdjustmentController::class, 'create'])->name('adjustments.create');
        Route::post('adjustments', [StockAdjustmentController::class, 'store'])->name('adjustments.store');
        Route::get('adjustments/{adjustment}', [StockAdjustmentController::class, 'show'])->name('adjustments.show');
        Route::post('adjustments/{adjustment}/approve', [StockAdjustmentController::class, 'approve'])->name('adjustments.approve');
        Route::post('adjustments/{adjustment}/cancel', [StockAdjustmentController::class, 'cancel'])->name('adjustments.cancel');

        // Stock Ledger / Transactions
        Route::get('transactions', [StockTransactionController::class, 'index'])->name('transactions.index');
        Route::get('transactions/export', [StockTransactionController::class, 'export'])->middleware('throttle:30,1')->name('transactions.export');

        // Reports
        Route::get('reports/low-stock', [InventoryReportController::class, 'lowStockReport'])->name('reports.low-stock');
        Route::post('reports/low-stock/create-pr', [InventoryReportController::class, 'createPrFromLowStock'])->name('reports.low-stock.create-pr');
        Route::get('reports/expiry', fn() => redirect()->route('inventory.batches.index'))->name('reports.expiry');
        Route::get('reports/valuation', [InventoryReportController::class, 'valuationReport'])->name('reports.valuation');
        Route::get('reports/valuation/export', [InventoryReportController::class, 'exportValuationReport'])->middleware('throttle:30,1')->name('reports.valuation.export');

        // Weekly Market Prices (joint products; entered per week, approved by the managing director)
        Route::get('market-prices', [MarketPriceController::class, 'index'])->name('market-prices.index');
        Route::get('market-prices/create', [MarketPriceController::class, 'create'])->name('market-prices.create');
        Route::post('market-prices', [MarketPriceController::class, 'store'])->name('market-prices.store');
        Route::post('market-prices/{week}/decide', [MarketPriceController::class, 'decide'])->where('week', '\d{4}-\d{2}-\d{2}')->name('market-prices.decide');

        // Barcode Generator
        Route::get('barcodes', [BarcodeController::class, 'index'])->name('barcodes.index');
        Route::get('barcodes/serials/{product}', [BarcodeController::class, 'getSerials'])->name('barcodes.serials');
        Route::post('barcodes/print', [BarcodeController::class, 'print'])->name('barcodes.print');

        // Stock Reservations
        Route::get('reservations', [StockReservationController::class, 'index'])->name('reservations.index');
        Route::post('reservations/{reservation}/release', [StockReservationController::class, 'release'])->name('reservations.release');

        // Material Requirements Routes (/inventory/material-requirements)
        Route::get('material-requirements', [MaterialRequirementController::class, 'index'])->name('material-requirements.index');
        Route::get('material-requirements/create', [MaterialRequirementController::class, 'create'])->name('material-requirements.create');
        Route::post('material-requirements', [MaterialRequirementController::class, 'store'])->name('material-requirements.store');
        Route::get('material-requirements/{delivery}', [MaterialRequirementController::class, 'show'])->name('material-requirements.show');
        Route::post('material-requirements/{delivery}/ship', [MaterialRequirementController::class, 'ship'])->name('material-requirements.ship');
        Route::post('material-requirements/{delivery}/cancel', [MaterialRequirementController::class, 'cancel'])->name('material-requirements.cancel');
        Route::post('material-requirements/{delivery}/release', [MaterialRequirementController::class, 'releaseForDispatch'])->name('material-requirements.release');

        Route::post('material-requirements/items/{itemId}/warehouse', [MaterialRequirementController::class, 'updateWarehouse'])->name('material-requirements.update-warehouse');
        Route::post('material-requirements/items/{itemId}/reserve', [MaterialRequirementController::class, 'reserveQty'])->name('material-requirements.reserve-qty');
        Route::post('material-requirements/items/{itemId}/indent', [MaterialRequirementController::class, 'mockIndent'])->name('material-requirements.mock-indent');
        Route::post('material-requirements/items/{itemId}/mo', [MaterialRequirementController::class, 'mockMo'])->name('material-requirements.mock-mo');
        Route::post('material-requirements/{delivery}/picking', [MaterialRequirementController::class, 'startPicking'])->name('material-requirements.picking');
        Route::post('material-requirements/{delivery}/pack', [MaterialRequirementController::class, 'pack'])->name('material-requirements.pack');
        Route::post('material-requirements/{delivery}/dispatch', [MaterialRequirementController::class, 'dispatch'])->name('material-requirements.dispatch');
        Route::post('material-requirements/{delivery}/dispatch-order', [MaterialRequirementController::class, 'storeDispatchOrder'])->name('material-requirements.dispatch-order.store');
        Route::post('material-requirements/{delivery}/deliver', [MaterialRequirementController::class, 'deliver'])->name('material-requirements.deliver');

        // MRP & Shortage Analysis Routes (/inventory/mrp-shortage)
        Route::get('mrp-shortage', [MrpShortageController::class, 'index'])->name('mrp-shortage.index');
        Route::get('mrp-shortage/calculate', [MrpShortageController::class, 'calculate'])->name('mrp-shortage.calculate');
        Route::post('mrp-shortage/generate-pr', [MrpShortageController::class, 'generatePr'])->name('mrp-shortage.generate-pr');
        Route::post('mrp-shortage/generate-joint-pr', [MrpShortageController::class, 'generateJointPr'])->name('mrp-shortage.generate-joint-pr');

        // Material Requests (Prod) Routes (/inventory/material-requests)
        Route::get('material-requests/export', [MaterialRequestController::class, 'export'])->middleware('throttle:30,1')->name('material-requests.export');
        Route::get('material-requests', [MaterialRequestController::class, 'index'])->name('material-requests.index');
        Route::get('material-requests/{id}', [MaterialRequestController::class, 'show'])->name('material-requests.show');
        Route::post('material-requests/items/{id}/reserve', [MaterialRequestController::class, 'reserve'])->name('material-requests.reserve');
        Route::post('material-requests/items/{id}/issue', [MaterialRequestController::class, 'issue'])->name('material-requests.issue');
        Route::post('material-requests/items/{id}/create-pr', [MaterialRequestController::class, 'createPurchaseRequisition'])->name('material-requests.create-pr');
        Route::post('material-requests/{id}/bulk-action', [MaterialRequestController::class, 'bulkAction'])->name('material-requests.bulk-action');

        // Transporter Master Routes (/inventory/transporters)
        Route::get('transporters', [\App\Domains\Platform\Controllers\TransporterController::class, 'index'])->name('transporters.index');
        Route::post('transporters', [\App\Domains\Platform\Controllers\TransporterController::class, 'store'])->name('transporters.store');
        Route::put('transporters/{transporter}', [\App\Domains\Platform\Controllers\TransporterController::class, 'update'])->name('transporters.update');
        Route::delete('transporters/{transporter}', [\App\Domains\Platform\Controllers\TransporterController::class, 'destroy'])->name('transporters.destroy');
        Route::post('transporters/quick-create', [\App\Domains\Platform\Controllers\TransporterController::class, 'quickCreate'])->name('transporters.quick-create');

        // Dispatch Orders Routes (/inventory/dispatches)
        Route::get('dispatches', [DispatchOrderController::class, 'index'])->name('dispatches.index');
        Route::get('dispatches/export', [DispatchOrderController::class, 'export'])->middleware('throttle:30,1')->name('dispatches.export');
        Route::get('dispatches/create', [DispatchOrderController::class, 'create'])->name('dispatches.create');
        Route::post('dispatches', [DispatchOrderController::class, 'store'])->name('dispatches.store');
        Route::get('dispatches/material-requirements', [DispatchOrderController::class, 'pendingMaterialRequirements'])->name('dispatches.pending-mr');
        Route::get('dispatches/sales-order-invoices', [DispatchOrderController::class, 'getSalesOrderInvoices'])->name('dispatches.sales-order-invoices');
        Route::get('dispatches/available-serials', [DispatchOrderController::class, 'getAvailableSerials'])->name('dispatches.available-serials');
        Route::get('dispatches/available-batches', [DispatchOrderController::class, 'getAvailableBatches'])->name('dispatches.available-batches');
        Route::get('dispatches/warehouse/{warehouse}/address', [DispatchOrderController::class, 'warehouseAddress'])->name('dispatches.warehouse-address');
        Route::get('dispatches/{dispatch}/pdf', [DispatchOrderController::class, 'downloadChallan'])->name('dispatches.download-challan');
        Route::post('dispatches/{dispatch}/pod', [DispatchOrderController::class, 'uploadPod'])->name('dispatches.upload-pod');
        Route::get('dispatches/{dispatch}', [DispatchOrderController::class, 'show'])->name('dispatches.show');
        Route::post('dispatches/{dispatch}/confirm', [DispatchOrderController::class, 'confirm'])->name('dispatches.confirm');
        Route::post('dispatches/{dispatch}/ship', [DispatchOrderController::class, 'ship'])->name('dispatches.ship');
        Route::post('dispatches/{dispatch}/cancel', [DispatchOrderController::class, 'cancel'])->name('dispatches.cancel');
    });

Route::post('products/quick-create', [ProductController::class, 'quickCreate'])
    ->name('products.quick-create');
Route::post('uoms/quick-create', [UomController::class, 'quickCreate'])
    ->name('uoms.quick-create');
Route::post('warehouses/quick-create', [WarehouseController::class, 'quickCreate'])
    ->name('warehouses.quick-create');
