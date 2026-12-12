<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BOM page, Percentage / Manual entry mode (mineral demo, 2026-12-12).
 * production_boms.entry_mode: how the component lines were typed (manual = bags / kg, percentage = % of the header weight).
 * routing_operation_materials.percentage: the percent a line was typed as, kept so a re-opened BOM shows 40 / 60 again.
 * The line's quantity stays in the component's own unit; the percentage is only the entry help.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_boms', function (Blueprint $table) {
            if (! Schema::hasColumn('production_boms', 'entry_mode')) {
                $table->string('entry_mode', 12)->default('manual')->after('usage_context');
            }
        });

        Schema::table('production_routing_operation_materials', function (Blueprint $table) {
            if (! Schema::hasColumn('production_routing_operation_materials', 'percentage')) {
                $table->decimal('percentage', 9, 4)->nullable()->after('quantity');
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_routing_operation_materials', function (Blueprint $table) {
            if (Schema::hasColumn('production_routing_operation_materials', 'percentage')) {
                $table->dropColumn('percentage');
            }
        });
        Schema::table('production_boms', function (Blueprint $table) {
            if (Schema::hasColumn('production_boms', 'entry_mode')) {
                $table->dropColumn('entry_mode');
            }
        });
    }
};
