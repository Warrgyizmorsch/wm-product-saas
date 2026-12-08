<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Weighbridge module (VCI PDF 5.2 to 5.4): inbound tickets, the return challan and gate pass of a rejected tanker,
 * and purchase_returns.stock_effect (a return of goods that never entered stock must not take stock out).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('weighbridge_tickets')) {
            Schema::create('weighbridge_tickets', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();

                $table->string('ticket_number', 40);
                $table->string('direction', 10)->default('inbound'); // inbound now; outbound (dispatch) later
                $table->date('ticket_date');
                $table->string('vehicle_number', 40)->index();
                $table->string('driver_name', 100)->nullable();

                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->unsignedBigInteger('purchase_order_id')->nullable()->index();
                $table->unsignedBigInteger('product_id')->nullable()->index();
                $table->unsignedBigInteger('machine_id')->nullable(); // the weighbridge machine (production_machines)

                // Weights in kg; net_qty is the quantity in the item's own unit (MT items: net kg / 1000)
                $table->decimal('gross_kg', 12, 3);
                $table->decimal('tare_kg', 12, 3);
                $table->decimal('net_kg', 12, 3);
                $table->decimal('net_qty', 14, 4);
                $table->string('uom_code', 20)->nullable();
                $table->dateTime('in_time')->nullable();
                $table->dateTime('out_time')->nullable();

                $table->string('mode', 10)->default('auto');          // auto | manual
                $table->text('manual_reason')->nullable();
                $table->string('manual_status', 12)->nullable();      // pending | approved (manual mode only)
                $table->unsignedBigInteger('manual_approved_by')->nullable();
                $table->dateTime('manual_approved_at')->nullable();
                $table->string('camera_reference', 100)->nullable();

                $table->decimal('tare_variance_percent', 8, 3)->nullable();
                $table->boolean('tare_flag')->default(false);          // tare differs more than 1% from the vehicle's last tare

                $table->unsignedBigInteger('operator_id')->nullable();
                $table->unsignedBigInteger('quality_inspection_id')->nullable()->index();
                $table->string('disposition', 12)->nullable();         // accepted | rejected (from the approved inspection)
                $table->string('location', 40)->nullable();            // Quarantine for a rejected tanker
                $table->string('yard_status', 10)->default('in_yard'); // in_yard | left
                $table->unsignedBigInteger('goods_receipt_note_id')->nullable()->index();
                $table->text('remarks')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'ticket_number'], 'wb_tickets_tenant_number_unique');
            });
        }

        if (!Schema::hasTable('return_challans')) {
            Schema::create('return_challans', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('challan_number', 40);
                $table->date('challan_date');
                $table->unsignedBigInteger('weighbridge_ticket_id')->index();
                $table->unsignedBigInteger('vendor_id')->nullable();
                $table->unsignedBigInteger('purchase_order_id')->nullable();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->decimal('quantity', 14, 4);
                $table->string('uom_code', 20)->nullable();
                $table->string('vehicle_number', 40)->nullable();
                $table->text('reason')->nullable();
                $table->unsignedBigInteger('purchase_return_id')->nullable()->index(); // the debit note (Purchase Return)
                $table->unsignedBigInteger('issued_by')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'challan_number'], 'return_challans_tenant_number_unique');
            });
        }

        if (!Schema::hasTable('gate_passes')) {
            Schema::create('gate_passes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('gate_pass_number', 40);
                $table->string('pass_type', 30)->default('rejected_return');
                $table->unsignedBigInteger('weighbridge_ticket_id')->index();
                $table->unsignedBigInteger('return_challan_id')->nullable()->index();
                $table->string('vehicle_number', 40)->nullable();
                $table->string('driver_name', 100)->nullable();
                $table->unsignedBigInteger('vendor_id')->nullable();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->decimal('quantity', 14, 4)->nullable();
                $table->text('reason')->nullable();
                $table->string('status', 10)->default('issued'); // issued | exited
                $table->unsignedBigInteger('issued_by')->nullable();
                $table->dateTime('issued_at')->nullable();
                $table->dateTime('exited_at')->nullable();
                $table->unsignedBigInteger('exited_by')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'gate_pass_number'], 'gate_passes_tenant_number_unique');
            });
        }

        if (Schema::hasTable('purchase_returns') && !Schema::hasColumn('purchase_returns', 'stock_effect')) {
            Schema::table('purchase_returns', function (Blueprint $table) {
                // false = the goods never entered stock (rejected at the gate), approving must not take stock out
                $table->boolean('stock_effect')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_returns') && Schema::hasColumn('purchase_returns', 'stock_effect')) {
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->dropColumn('stock_effect');
            });
        }
        Schema::dropIfExists('gate_passes');
        Schema::dropIfExists('return_challans');
        Schema::dropIfExists('weighbridge_tickets');
    }
};
