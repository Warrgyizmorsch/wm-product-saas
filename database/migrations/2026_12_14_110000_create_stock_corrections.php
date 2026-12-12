<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-04 — Stock Correction module: stock moves between PRODUCTS (product correction A to B linked to a production / purchase order,
 * or repack inside one product family). QC stages are mapped in stock_correction_qc, the optional one-time process is logged in
 * stock_correction_process_logs. production_orders.output_product_id lets a correction change the product a production order receives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_corrections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('branch_id')->nullable()->index();
            $table->string('correction_number', 30)->nullable();
            $table->string('type', 12);                       // product | repack
            $table->string('status', 20)->default('draft');   // draft | submitted | approved | rejected | blocked | completed | scrapped | cancelled
            $table->string('source_type', 20)->nullable();    // production_order | purchase_order (product correction only)
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('from_product_id');
            $table->unsignedBigInteger('to_product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->decimal('from_quantity', 15, 4);           // in the from product's own unit (bags, kg ...)
            $table->decimal('to_quantity', 15, 4);             // in the to product's own unit
            $table->decimal('quantity_kg', 15, 4)->default(0);
            $table->decimal('extra_cost', 15, 4)->nullable();  // optional cost of the change, added to the stock value of the to product
            $table->text('reason')->nullable();
            $table->boolean('process_required')->default(false);
            $table->text('process_description')->nullable();
            $table->string('process_status', 12)->default('none'); // none | running | done
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('stock_out_transaction_id')->nullable();
            $table->unsignedBigInteger('stock_in_transaction_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('stock_correction_qc', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('stock_correction_id')->index();
            $table->string('stage', 8);                         // before | after (before approval / after approval)
            $table->unsignedBigInteger('quality_plan_id');
            $table->unsignedBigInteger('inspection_id')->nullable();
            $table->timestamps();

            $table->unique(['stock_correction_id', 'stage'], 'sc_qc_stage_unique');
        });

        Schema::create('stock_correction_process_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('stock_correction_id')->index();
            $table->string('event', 10)->default('note');      // start | note | finish
            $table->text('entry')->nullable();
            $table->decimal('quantity', 15, 4)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('logged_at')->nullable();
            $table->timestamps();
        });

        Schema::table('production_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('output_product_id')->nullable()->after('current_composition_id');
        });
    }

    public function down(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropColumn('output_product_id');
        });
        Schema::dropIfExists('stock_correction_process_logs');
        Schema::dropIfExists('stock_correction_qc');
        Schema::dropIfExists('stock_corrections');
    }
};
