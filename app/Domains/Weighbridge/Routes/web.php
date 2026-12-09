<?php

use App\Domains\Weighbridge\Controllers\DispatchTicketController;
use App\Domains\Weighbridge\Controllers\WeighbridgeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Weighbridge Web Routes (/weighbridge)
|--------------------------------------------------------------------------
| There is no update or delete route for a ticket: a saved ticket is immutable (PDF 11).
*/

Route::prefix('weighbridge')
    ->as('weighbridge.')
    ->group(function (): void {
        Route::get('/', [WeighbridgeController::class, 'index'])->name('tickets.index');
        Route::get('tickets/create', [WeighbridgeController::class, 'create'])->name('tickets.create');
        Route::post('tickets', [WeighbridgeController::class, 'store'])->name('tickets.store');
        Route::get('tickets/{id}', [WeighbridgeController::class, 'show'])->whereNumber('id')->name('tickets.show');
        Route::post('tickets/{id}/approve-manual', [WeighbridgeController::class, 'approveManual'])->whereNumber('id')->name('tickets.approve-manual');
        Route::post('tickets/{id}/inspect', [WeighbridgeController::class, 'inspect'])->whereNumber('id')->name('tickets.inspect');
        Route::post('tickets/{id}/send-back', [WeighbridgeController::class, 'sendBack'])->whereNumber('id')->name('tickets.send-back');

        // Outward (dispatch) tickets D-0001.. : weigh, ship (stock out + COGS + invoice), record what the customer unloaded
        Route::get('dispatch', [DispatchTicketController::class, 'index'])->name('dispatch.index');
        Route::get('dispatch/create', [DispatchTicketController::class, 'create'])->name('dispatch.create');
        Route::post('dispatch', [DispatchTicketController::class, 'store'])->name('dispatch.store');
        Route::get('dispatch/{id}', [DispatchTicketController::class, 'show'])->whereNumber('id')->name('dispatch.show');
        Route::post('dispatch/{id}/ship', [DispatchTicketController::class, 'ship'])->whereNumber('id')->name('dispatch.ship');
        Route::post('dispatch/{id}/unloading', [DispatchTicketController::class, 'unloading'])->whereNumber('id')->name('dispatch.unloading');

        // GRN from tickets (needs grns.create)
        Route::get('receive', [WeighbridgeController::class, 'receiveForm'])->name('receive');
        Route::post('receive', [WeighbridgeController::class, 'receiveStore'])->name('receive.store');

        // Rejected tankers: gate pass, return challan, debit note
        Route::get('gate-passes', [WeighbridgeController::class, 'gatePasses'])->name('gate-passes.index');
        Route::get('gate-passes/{id}', [WeighbridgeController::class, 'gatePass'])->whereNumber('id')->name('gate-passes.show');
        Route::post('gate-passes/{id}/exit', [WeighbridgeController::class, 'exitGatePass'])->whereNumber('id')->name('gate-passes.exit');
        Route::get('return-challans', [WeighbridgeController::class, 'returnChallans'])->name('return-challans.index');
        Route::get('return-challans/{id}', [WeighbridgeController::class, 'returnChallan'])->whereNumber('id')->name('return-challans.show');
        Route::post('return-challans/debit-note', [WeighbridgeController::class, 'raiseDebitNote'])->name('return-challans.debit-note');
    });
