<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('production_order_material_extras')) {
            Schema::table('production_order_material_extras', function (Blueprint $table) {
                if (!Schema::hasColumn('production_order_material_extras', 'rework_order_id')) {
                    $table->unsignedBigInteger('rework_order_id')->nullable()->after('production_order_operation_id');
                    $table->foreign('rework_order_id', 'pome_rwk_fk')
                        ->references('id')->on('production_rework_orders')->nullOnDelete();
                }
                if (!Schema::hasColumn('production_order_material_extras', 'unit_cost')) {
                    $table->decimal('unit_cost', 14, 4)->default(0)->after('quantity');
                }
                if (!Schema::hasColumn('production_order_material_extras', 'total_cost')) {
                    $table->decimal('total_cost', 14, 4)->default(0)->after('unit_cost');
                }
            });
        }

        if (Schema::hasTable('production_rework_orders')) {
            Schema::table('production_rework_orders', function (Blueprint $table) {
                if (!Schema::hasColumn('production_rework_orders', 'material_consumed_cost')) {
                    $table->decimal('material_consumed_cost', 14, 4)->default(0)->after('actual_cost');
                }
                if (!Schema::hasColumn('production_rework_orders', 'material_consumption_logged')) {
                    $table->boolean('material_consumption_logged')->default(false)->after('material_consumed_cost');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('production_order_material_extras')) {
            Schema::table('production_order_material_extras', function (Blueprint $table) {
                if (Schema::hasColumn('production_order_material_extras', 'rework_order_id')) {
                    $table->dropForeign('pome_rwk_fk');
                    $table->dropColumn('rework_order_id');
                }
                if (Schema::hasColumn('production_order_material_extras', 'total_cost')) {
                    $table->dropColumn('total_cost');
                }
                if (Schema::hasColumn('production_order_material_extras', 'unit_cost')) {
                    $table->dropColumn('unit_cost');
                }
            });
        }

        if (Schema::hasTable('production_rework_orders')) {
            Schema::table('production_rework_orders', function (Blueprint $table) {
                if (Schema::hasColumn('production_rework_orders', 'material_consumption_logged')) {
                    $table->dropColumn('material_consumption_logged');
                }
                if (Schema::hasColumn('production_rework_orders', 'material_consumed_cost')) {
                    $table->dropColumn('material_consumed_cost');
                }
            });
        }
    }
};
