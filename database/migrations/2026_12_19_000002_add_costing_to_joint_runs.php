<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Joint run costing (VCI PDF 7.2, 7.3, 8.4 J4 to J6): what the run cost, the conversion cost of the hours run, the abnormal loss
 * valued at the average cost per MT of input, and the allocation of the rest to the joint products.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('production_joint_runs')) {
            Schema::table('production_joint_runs', function (Blueprint $table) {
                if (!Schema::hasColumn('production_joint_runs', 'costing_status')) {
                    $table->decimal('run_hours', 16, 4)->nullable();
                    $table->decimal('material_cost', 18, 2)->default(0);        // tar + chemicals issued to the run
                    $table->decimal('conversion_cost', 18, 2)->default(0);      // hours x the section's rates (fuel, power, labour, ...)
                    $table->json('conversion_breakdown')->nullable();
                    $table->decimal('total_cost', 18, 2)->default(0);
                    $table->decimal('avg_cost_per_mt', 18, 4)->default(0);      // total cost / MT charged
                    $table->decimal('abnormal_loss_value', 18, 2)->default(0);
                    $table->string('allocation_method', 20)->default('sales_value');
                    $table->string('costing_status', 12)->default('none');      // none | wip (material + conversion booked) | complete (output booked)
                    $table->unsignedBigInteger('materials_journal_id')->nullable();
                    $table->unsignedBigInteger('conversion_journal_id')->nullable();
                    $table->unsignedBigInteger('output_journal_id')->nullable();
                    $table->dateTime('costed_at')->nullable();
                }
            });
        }

        if (!Schema::hasTable('production_joint_run_allocations')) {
            Schema::create('production_joint_run_allocations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('production_order_id')->index();
                $table->unsignedBigInteger('product_id');
                $table->decimal('quantity', 16, 4);
                $table->decimal('price', 16, 4)->default(0);                   // approved weekly market price used
                $table->date('price_week')->nullable();
                $table->decimal('sales_value', 18, 2)->default(0);
                $table->decimal('allocated_cost', 18, 2)->default(0);
                $table->decimal('cost_per_mt', 18, 4)->default(0);
                $table->string('method', 20)->default('sales_value');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_joint_run_allocations');
    }
};
