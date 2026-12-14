<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('plant_production_logs')) {
            Schema::create('plant_production_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->unsignedBigInteger('plant_id')->index();
                $table->date('log_date')->index();
                $table->string('log_mode', 20)->default('daily'); // daily | shift
                $table->unsignedBigInteger('shift_id')->nullable();
                $table->string('shift_name', 100)->nullable();
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['tenant_id', 'plant_id', 'log_date'], 'plant_logs_tenant_plant_date_idx');
            });
        }

        if (! Schema::hasTable('plant_production_entries')) {
            Schema::create('plant_production_entries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('plant_production_log_id')->index();
                $table->unsignedBigInteger('sales_order_id')->nullable()->index();
                $table->unsignedBigInteger('sales_order_item_id')->nullable()->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->string('supervisor_name', 255);
                $table->decimal('running_hours', 10, 2)->default(0);
                $table->decimal('units_consumed', 12, 2)->default(0);
                $table->string('labor_type', 20)->default('count'); // count | cost
                $table->decimal('labor_value', 12, 2)->default(0);
                $table->decimal('produced_qty_mt', 14, 4)->default(0);
                $table->string('packing_type', 100)->nullable();
                $table->decimal('bag_size_kg', 12, 4)->nullable();
                $table->decimal('bags_count', 14, 4)->nullable();
                $table->unsignedBigInteger('bag_product_id')->nullable();
                $table->decimal('bag_qty_consumed', 14, 4)->nullable();
                $table->text('remarks')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('plant_production_raw_materials')) {
            Schema::create('plant_production_raw_materials', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('plant_production_entry_id')->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->decimal('quantity_mt', 14, 4)->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plant_production_raw_materials');
        Schema::dropIfExists('plant_production_entries');
        Schema::dropIfExists('plant_production_logs');
    }
};
