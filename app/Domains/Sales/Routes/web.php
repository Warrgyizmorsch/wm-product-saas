<?php

use App\Domains\Sales\Controllers\SalesOrderController;
use App\Domains\Sales\Controllers\MaterialRequestController;
use App\Domains\Sales\Controllers\MaterialRequirementController;
use Illuminate\Support\Facades\Route;

Route::prefix('sales')
    ->as('sales.')
    ->group(function (): void {
        Route::get('orders', [SalesOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/export', [SalesOrderController::class, 'export'])->name('orders.export');
        Route::get('orders/create', [SalesOrderController::class, 'create'])->name('orders.create');
        Route::post('orders', [SalesOrderController::class, 'store'])->name('orders.store');
        Route::get('orders/{order}', [SalesOrderController::class, 'show'])->name('orders.show');
        Route::get('orders/{order}/edit', [SalesOrderController::class, 'edit'])->name('orders.edit');
        Route::put('orders/{order}', [SalesOrderController::class, 'update'])->name('orders.update');
        Route::delete('orders/{order}', [SalesOrderController::class, 'destroy'])->name('orders.destroy');
        Route::post('orders/{order}/confirm', [SalesOrderController::class, 'confirm'])->name('orders.confirm');
        Route::post('orders/{order}/cancel', [SalesOrderController::class, 'cancel'])->name('orders.cancel');
        Route::post('orders/{order}/short-close', [SalesOrderController::class, 'shortClose'])->name('orders.short-close');
        Route::get('orders/{order}/download', [SalesOrderController::class, 'downloadPdf'])->name('orders.download');

        // Material Requirements Routes (Alias Redirects to /inventory/material-requirements)
        Route::get('material-requirements', [MaterialRequirementController::class, 'index'])->name('material-requirements.index');
        Route::get('material-requirements/create', fn(\Illuminate\Http\Request $request) => redirect()->route('inventory.material-requirements.create', $request->query()))->name('material-requirements.create');
        Route::post('material-requirements', [MaterialRequirementController::class, 'store'])->name('material-requirements.store');
        Route::get('material-requirements/{delivery}', fn($delivery) => redirect()->route('inventory.material-requirements.show', $delivery))->name('material-requirements.show');
        Route::post('material-requirements/{delivery}/ship', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'ship'])->name('material-requirements.ship');
        Route::post('material-requirements/{delivery}/cancel', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'cancel'])->name('material-requirements.cancel');
        Route::post('material-requirements/{delivery}/release', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'releaseForDispatch'])->name('material-requirements.release');

        Route::post('material-requirements/items/{itemId}/warehouse', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'updateWarehouse'])->name('material-requirements.update-warehouse');
        Route::post('material-requirements/items/{itemId}/reserve', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'reserveQty'])->name('material-requirements.reserve-qty');
        Route::post('material-requirements/items/{itemId}/indent', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'mockIndent'])->name('material-requirements.mock-indent');
        Route::post('material-requirements/items/{itemId}/mo', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'mockMo'])->name('material-requirements.mock-mo');
        Route::post('material-requirements/{delivery}/picking', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'startPicking'])->name('material-requirements.picking');
        Route::post('material-requirements/{delivery}/pack', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'pack'])->name('material-requirements.pack');
        Route::post('material-requirements/{delivery}/dispatch', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'dispatch'])->name('material-requirements.dispatch');
        Route::post('material-requirements/{delivery}/dispatch-order', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'storeDispatchOrder'])->name('material-requirements.dispatch-order.store');
        Route::post('material-requirements/{delivery}/deliver', [\App\Domains\Sales\Controllers\MaterialRequirementController::class, 'deliver'])->name('material-requirements.deliver');

        // Material Requests (Prod) Routes (Alias Redirects to /inventory/material-requests)
        Route::get('material-requests/export', [\App\Domains\Sales\Controllers\MaterialRequestController::class, 'export'])->name('sales.material-requests.export');
        Route::get('material-requests', fn() => redirect()->route('inventory.material-requests.index'))->name('material-requests.index');
        Route::get('material-requests/{id}', fn($id) => redirect()->route('inventory.material-requests.show', $id))->name('material-requests.show');
        Route::post('material-requests/items/{id}/reserve', [MaterialRequestController::class, 'reserve'])->name('material-requests.reserve');
        Route::post('material-requests/items/{id}/issue', [MaterialRequestController::class, 'issue'])->name('material-requests.issue');
        Route::post('material-requests/items/{id}/create-pr', [MaterialRequestController::class, 'createPurchaseRequisition'])->name('material-requests.create-pr');
        Route::post('material-requests/{id}/bulk-action', [MaterialRequestController::class, 'bulkAction'])->name('material-requests.bulk-action');
        // Transporter Master Routes (Alias Redirect to Platform Transporters)
        Route::get('transporters', fn() => redirect()->route('platform.transporters.index'))->name('transporters.index');

        // Dispatch Orders Routes (Alias Redirects to /inventory/dispatches)
        Route::get('dispatches', fn() => redirect()->route('inventory.dispatches.index'))->name('dispatches.index');
        Route::get('dispatches/export', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'export'])->name('dispatches.export');
        Route::get('dispatches/create', fn() => redirect()->route('inventory.dispatches.create', request()->query()))->name('dispatches.create');
        Route::post('dispatches', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'store'])->name('dispatches.store');
        Route::get('dispatches/material-requirements', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'pendingMaterialRequirements'])->name('dispatches.pending-mr');
        Route::get('dispatches/sales-order-invoices', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'getSalesOrderInvoices'])->name('dispatches.sales-order-invoices');
        Route::get('dispatches/available-serials', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'getAvailableSerials'])->name('dispatches.available-serials');
        Route::get('dispatches/available-batches', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'getAvailableBatches'])->name('dispatches.available-batches');
        Route::get('dispatches/warehouse/{warehouse}/address', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'warehouseAddress'])->name('dispatches.warehouse-address');
        Route::get('dispatches/{dispatch}/pdf', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'downloadChallan'])->name('dispatches.download-challan');
        Route::post('dispatches/{dispatch}/pod', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'uploadPod'])->name('dispatches.upload-pod');
        Route::post('dispatches/{dispatch}/update-tracking', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'updateTracking'])->name('dispatches.update-tracking');
        Route::get('dispatches/{dispatch}', fn($dispatch) => redirect()->route('inventory.dispatches.show', $dispatch))->name('dispatches.show');
        Route::post('dispatches/{dispatch}/confirm', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'confirm'])->name('dispatches.confirm');
        Route::post('dispatches/{dispatch}/ship', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'ship'])->name('dispatches.ship');
        Route::post('dispatches/{dispatch}/cancel', [\App\Domains\Sales\Controllers\DispatchOrderController::class, 'cancel'])->name('dispatches.cancel');

        // Invoices Routes
        Route::get('invoices', [\App\Domains\Sales\Controllers\InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('invoices/export', [\App\Domains\Sales\Controllers\InvoiceController::class, 'export'])->name('invoices.export');
        Route::get('invoices/create', [\App\Domains\Sales\Controllers\InvoiceController::class, 'create'])->name('invoices.create');
        Route::post('invoices', [\App\Domains\Sales\Controllers\InvoiceController::class, 'store'])->name('invoices.store');
        Route::get('invoices/{invoice}', [\App\Domains\Sales\Controllers\InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('invoices/{invoice}/preview-pdf', [\App\Domains\Sales\Controllers\InvoiceController::class, 'viewPdf'])->name('invoices.previewPdf');
        Route::get('invoices/{invoice}/download', [\App\Domains\Sales\Controllers\InvoiceController::class, 'downloadPdf'])->name('invoices.download');
        Route::post('invoices/{invoice}/send-email', [\App\Domains\Sales\Controllers\InvoiceController::class, 'sendEmail'])->name('invoices.sendEmail');
        Route::post('invoices/{invoice}/send-whatsapp', [\App\Domains\Sales\Controllers\InvoiceController::class, 'sendWhatsApp'])->name('invoices.sendWhatsApp');
        Route::post('invoices/{invoice}/post', [\App\Domains\Sales\Controllers\InvoiceController::class, 'post'])->name('invoices.post');
        Route::post('invoices/{invoice}/credit-note', [\App\Domains\Sales\Controllers\InvoiceController::class, 'storeCreditNote'])->name('invoices.credit-note');
        Route::post('invoices/{invoice}/send', [\App\Domains\Sales\Controllers\InvoiceController::class, 'send'])->name('invoices.send');
        Route::post('invoices/{invoice}/pay', [\App\Domains\Sales\Controllers\InvoiceController::class, 'pay'])->name('invoices.pay');
        Route::post('invoices/{invoice}/apply-advance', [\App\Domains\Sales\Controllers\InvoiceController::class, 'applyAdvance'])->name('invoices.apply-advance');
        Route::post('invoices/{invoice}/remove-advance/{allocation}', [\App\Domains\Sales\Controllers\InvoiceController::class, 'removeAdvance'])->name('invoices.remove-advance');

        // E-Invoice & E-Way Bill Routes
        Route::post('invoices/{id}/einvoice/generate', [\App\Domains\Sales\Controllers\EInvoiceController::class, 'generateEInvoice'])->name('invoices.einvoice.generate');
        Route::post('invoices/{id}/einvoice/cancel', [\App\Domains\Sales\Controllers\EInvoiceController::class, 'cancelEInvoice'])->name('invoices.einvoice.cancel');
        Route::get('invoices/{id}/einvoice/export-json', [\App\Domains\Sales\Controllers\EInvoiceController::class, 'exportJson'])->name('invoices.einvoice.export-json');
        Route::post('invoices/{id}/eway-bill/generate', [\App\Domains\Sales\Controllers\EInvoiceController::class, 'generateEWayBill'])->name('invoices.ewaybill.generate');
        Route::post('invoices/{id}/eway-bill/cancel', [\App\Domains\Sales\Controllers\EInvoiceController::class, 'cancelEWayBill'])->name('invoices.ewaybill.cancel');

        // Payments Routes
        Route::get('payments', [\App\Domains\Sales\Controllers\CustomerPaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/export', [\App\Domains\Sales\Controllers\CustomerPaymentController::class, 'export'])->name('payments.export');
        Route::get('payments/create', [\App\Domains\Sales\Controllers\CustomerPaymentController::class, 'create'])->name('payments.create');
        Route::post('payments', [\App\Domains\Sales\Controllers\CustomerPaymentController::class, 'store'])->name('payments.store');
        Route::get('payments/{payment}', [\App\Domains\Sales\Controllers\CustomerPaymentController::class, 'show'])->name('payments.show');
        Route::get('payments/{payment}/download', [\App\Domains\Sales\Controllers\CustomerPaymentController::class, 'downloadPdf'])->name('payments.download');
        Route::post('payments/{payment}/confirm', [\App\Domains\Sales\Controllers\CustomerPaymentController::class, 'confirm'])->name('payments.confirm');

        // Returns Routes
        Route::get('returns', [\App\Domains\Sales\Controllers\SalesReturnController::class, 'index'])->name('returns.index');
        Route::get('returns/export', [\App\Domains\Sales\Controllers\SalesReturnController::class, 'export'])->name('returns.export');
        Route::get('returns/create', [\App\Domains\Sales\Controllers\SalesReturnController::class, 'create'])->name('returns.create');
        Route::post('returns', [\App\Domains\Sales\Controllers\SalesReturnController::class, 'store'])->name('returns.store');
        Route::get('returns/{return}', [\App\Domains\Sales\Controllers\SalesReturnController::class, 'show'])->name('returns.show');
        Route::get('returns/{return}/download', [\App\Domains\Sales\Controllers\SalesReturnController::class, 'downloadPdf'])->name('returns.download');
        Route::post('returns/{return}/approve', [\App\Domains\Sales\Controllers\SalesReturnController::class, 'approve'])->name('returns.approve');
        Route::post('returns/{return}/complete', [\App\Domains\Sales\Controllers\SalesReturnController::class, 'complete'])->name('returns.complete');

        // Sales Settings Routes
        Route::get('settings', [\App\Domains\Sales\Controllers\SalesSettingsController::class, 'index'])->name('settings.index');
        Route::post('settings/invoicing-policy', [\App\Domains\Sales\Controllers\SalesSettingsController::class, 'updateInvoicingPolicy'])->name('settings.update-invoicing-policy');
    });

// Customers & Self-Company Check (hosted under Sales until Company/Clients/Vendors tab is introduced)
Route::prefix('sales')
    ->group(function (): void {
        Route::get('customers', [\App\Domains\CRM\Controllers\CustomerController::class, 'index'])->name('crm.customers.index');
        Route::get('customers/export', [\App\Domains\CRM\Controllers\CustomerController::class, 'export'])->name('crm.customers.export');
        Route::get('customers/create', [\App\Domains\CRM\Controllers\CustomerController::class, 'create'])->name('crm.customers.create');
        Route::post('customers', [\App\Domains\CRM\Controllers\CustomerController::class, 'store'])->name('crm.customers.store');
        Route::post('customers/quick-create', [\App\Domains\CRM\Controllers\CustomerController::class, 'quickCreate'])->name('crm.customers.quick-create');
        Route::get('customers/{customer}', [\App\Domains\CRM\Controllers\CustomerController::class, 'show'])->name('crm.customers.show');
        Route::get('customers/{customer}/edit', [\App\Domains\CRM\Controllers\CustomerController::class, 'edit'])->name('crm.customers.edit');
        Route::put('customers/{customer}', [\App\Domains\CRM\Controllers\CustomerController::class, 'update'])->name('crm.customers.update');
        Route::patch('customers/{customer}/status', [\App\Domains\CRM\Controllers\CustomerController::class, 'updateStatus'])->name('crm.customers.updateStatus');
        Route::get('customers/{customer}/toggle-status', [\App\Domains\CRM\Controllers\CustomerController::class, 'toggleStatus'])->name('crm.customers.toggleStatus');

        Route::get('self-companies/check', [\App\Http\Controllers\InterCompanyController::class, 'check'])->name('crm.self-companies.check');
        Route::get('self-companies/options', [\App\Http\Controllers\InterCompanyController::class, 'options'])->name('crm.self-companies.options');
    });
