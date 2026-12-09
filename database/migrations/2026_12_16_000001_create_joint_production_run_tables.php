<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Joint-product production run (VCI PDF 6.1, 6.2, 6.5, S14, PRD-02, PRD-03).
 *
 *  - production_orders.production_type        standard (the routed order) | joint (one input, several outputs by yield %)
 *  - production_order_issues.tank_id / lot_reference   the tank the tar was drawn from and its lot (vendor lot A / B1)
 *  - production_joint_runs        one row per joint order: yield standard snapshot, run status, yield variance and its approval
 *  - production_joint_shift_logs  one row per shift: the charge from a tank, water, loss (outputs + water + loss = charge)
 *  - production_joint_shift_outputs  the quantity of each product of a shift, the batch and tank it went into
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('production_orders', 'production_type')) {
            Schema::table('production_orders', function (Blueprint $table) {
                $table->string('production_type', 20)->default('standard')->after('production_model')->index();
            });
        }

        Schema::table('production_order_issues', function (Blueprint $table) {
            if (!Schema::hasColumn('production_order_issues', 'tank_id')) {
                $table->unsignedBigInteger('tank_id')->nullable()->after('warehouse_id')->index();
            }
            if (!Schema::hasColumn('production_order_issues', 'lot_reference')) {
                $table->string('lot_reference', 60)->nullable()->after('tank_id');
            }
        });

        if (!Schema::hasTable('production_joint_runs')) {
            Schema::create('production_joint_runs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('production_order_id')->unique();
                $table->unsignedBigInteger('bom_id')->nullable()->index();
                $table->string('run_reference', 40)->index();
                $table->unsignedBigInteger('input_product_id');
                $table->decimal('planned_input', 16, 4);
                $table->json('standard_yields')->nullable();            // snapshot of the BOM outputs: product_id, yield %, std MT
                $table->string('status', 12)->default('planned');      // planned | running | completed
                $table->dateTime('started_at')->nullable();
                $table->dateTime('completed_at')->nullable();
                $table->string('variance_status', 12)->default('none'); // none | pending | approved | rejected
                $table->json('variance')->nullable();                   // computed yield variance lines
                $table->decimal('abnormal_loss_qty', 16, 4)->default(0);
                $table->unsignedBigInteger('variance_requested_by')->nullable();
                $table->unsignedBigInteger('variance_decided_by')->nullable();
                $table->dateTime('variance_decided_at')->nullable();
                $table->text('variance_reason')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('production_joint_shift_logs')) {
            Schema::create('production_joint_shift_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('production_order_id')->index();
                $table->date('shift_date');
                $table->unsignedBigInteger('shift_id')->nullable();
                $table->string('shift_code', 20);                        // C | A | B (PDF 6.2)
                $table->unsignedBigInteger('tank_id')->nullable();       // tank the charge came from
                $table->string('lot_reference', 60)->nullable();
                $table->unsignedBigInteger('issue_id')->nullable();      // production_order_issues row of the charge
                $table->decimal('charge_qty', 16, 4);
                $table->decimal('water_qty', 16, 4)->default(0);
                $table->decimal('loss_qty', 16, 4)->default(0);
                $table->dateTime('output_posted_at')->nullable();   // set when the shift output is posted
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('logged_by')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'production_order_id', 'shift_date', 'shift_code'], 'joint_shift_unique');
            });
        }

        if (!Schema::hasTable('production_joint_shift_outputs')) {
            Schema::create('production_joint_shift_outputs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('shift_log_id')->index();
                $table->unsignedBigInteger('production_order_id')->index();
                $table->unsignedBigInteger('product_id');
                $table->decimal('quantity', 16, 4);
                $table->unsignedBigInteger('tank_id')->nullable();
                $table->unsignedBigInteger('production_batch_id')->nullable();
                $table->unsignedBigInteger('receipt_id')->nullable();    // production_order_receipts row
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_joint_shift_outputs');
        Schema::dropIfExists('production_joint_shift_logs');
        Schema::dropIfExists('production_joint_runs');
        Schema::table('production_order_issues', function (Blueprint $table) {
            foreach (['lot_reference', 'tank_id'] as $c) {
                if (Schema::hasColumn('production_order_issues', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        if (Schema::hasColumn('production_orders', 'production_type')) {
            Schema::table('production_orders', function (Blueprint $table) {
                $table->dropColumn('production_type');
            });
        }
    }
};
