<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outward (dispatch) tickets, VCI PDF 8.1: D-0001.. in the Weighbridge. One ticket = one vehicle = one dispatch order = one invoice.
 * The ticket carries the sales order, the tank, the batch lots the stock came from and the vehicle's licensed capacity; after the customer
 * unloads, the unloaded and short quantities and the credit note for the short quantity are written back to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weighbridge_tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('sales_order_id')->nullable()->after('purchase_order_id')->index();
            $table->unsignedBigInteger('customer_id')->nullable()->after('sales_order_id')->index();
            $table->unsignedBigInteger('tank_id')->nullable()->after('customer_id');
            $table->string('batch_numbers', 255)->nullable()->after('tank_id');
            $table->unsignedBigInteger('dispatch_order_id')->nullable()->after('batch_numbers')->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->after('dispatch_order_id')->index();
            $table->decimal('vehicle_capacity_kg', 12, 3)->nullable()->after('invoice_id');
            $table->date('tare_date')->nullable()->after('vehicle_capacity_kg');
            $table->decimal('unloaded_qty', 14, 4)->nullable()->after('tare_date');
            $table->decimal('short_qty', 14, 4)->nullable()->after('unloaded_qty');
            $table->unsignedBigInteger('credit_note_id')->nullable()->after('short_qty');
            $table->dateTime('unloaded_at')->nullable()->after('credit_note_id');
        });

        Schema::table('dispatch_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('weighbridge_ticket_id')->nullable()->index();
        });

        Schema::table('dispatch_order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('tank_id')->nullable();
        });

        Schema::table('sales_returns', function (Blueprint $table) {
            // return = goods come back (stock restored); short_unloading = goods never arrived, credit note only (no stock, no COGS reversal)
            $table->string('return_kind', 20)->default('return');
        });
    }

    public function down(): void
    {
        Schema::table('sales_returns', fn (Blueprint $table) => $table->dropColumn('return_kind'));
        Schema::table('dispatch_order_items', fn (Blueprint $table) => $table->dropColumn('tank_id'));
        Schema::table('dispatch_orders', function (Blueprint $table) {
            $table->dropIndex(['weighbridge_ticket_id']);
            $table->dropColumn('weighbridge_ticket_id');
        });
        Schema::table('weighbridge_tickets', function (Blueprint $table) {
            foreach (['sales_order_id', 'customer_id', 'dispatch_order_id', 'invoice_id'] as $col) {
                $table->dropIndex([$col]);
            }
            $table->dropColumn(['sales_order_id', 'customer_id', 'tank_id', 'batch_numbers', 'dispatch_order_id', 'invoice_id', 'vehicle_capacity_kg',
                'tare_date', 'unloaded_qty', 'short_qty', 'credit_note_id', 'unloaded_at']);
        });
    }
};
