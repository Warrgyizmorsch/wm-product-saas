<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('production_order_scraps')) {
            Schema::table('production_order_scraps', function (Blueprint $table) {
                if (!Schema::hasColumn('production_order_scraps', 'source_mode')) {
                    $table->string('source_mode', 20)->default('from_consumed')->after('scrap_type');
                }
            });
        }

        if (Schema::hasTable('inventory_remnants')) {
            Schema::table('inventory_remnants', function (Blueprint $table) {
                if (!Schema::hasColumn('inventory_remnants', 'source_mode')) {
                    $table->string('source_mode', 20)->default('from_consumed')->after('measurement_type');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('production_order_scraps')) {
            Schema::table('production_order_scraps', function (Blueprint $table) {
                if (Schema::hasColumn('production_order_scraps', 'source_mode')) {
                    $table->dropColumn('source_mode');
                }
            });
        }

        if (Schema::hasTable('inventory_remnants')) {
            Schema::table('inventory_remnants', function (Blueprint $table) {
                if (Schema::hasColumn('inventory_remnants', 'source_mode')) {
                    $table->dropColumn('source_mode');
                }
            });
        }
    }
};
