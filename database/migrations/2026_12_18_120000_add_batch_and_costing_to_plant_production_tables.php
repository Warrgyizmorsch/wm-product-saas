<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plant_production_entries')) {
            Schema::table('plant_production_entries', function (Blueprint $table) {
                if (! Schema::hasColumn('plant_production_entries', 'batch_number')) {
                    $table->string('batch_number', 64)->nullable()->after('product_id')->index();
                }
                if (! Schema::hasColumn('plant_production_entries', 'bag_unit_cost')) {
                    $table->decimal('bag_unit_cost', 14, 4)->nullable()->after('bag_qty_consumed');
                }
                if (! Schema::hasColumn('plant_production_entries', 'bag_total_cost')) {
                    $table->decimal('bag_total_cost', 14, 4)->nullable()->after('bag_unit_cost');
                }
            });
        }

        if (Schema::hasTable('plant_production_raw_materials')) {
            Schema::table('plant_production_raw_materials', function (Blueprint $table) {
                if (! Schema::hasColumn('plant_production_raw_materials', 'unit_cost')) {
                    $table->decimal('unit_cost', 14, 4)->nullable()->after('quantity_mt');
                }
                if (! Schema::hasColumn('plant_production_raw_materials', 'total_cost')) {
                    $table->decimal('total_cost', 14, 4)->nullable()->after('unit_cost');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('plant_production_raw_materials')) {
            Schema::table('plant_production_raw_materials', function (Blueprint $table) {
                foreach (['unit_cost', 'total_cost'] as $col) {
                    if (Schema::hasColumn('plant_production_raw_materials', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('plant_production_entries')) {
            Schema::table('plant_production_entries', function (Blueprint $table) {
                foreach (['batch_number', 'bag_unit_cost', 'bag_total_cost'] as $col) {
                    if (Schema::hasColumn('plant_production_entries', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
