<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VCI demo: three plain per-hour cost rates on the section (maintenance, depreciation, lab and misc).
 * Stored in DB base currency like every other money value. They are added to the section's total
 * operating cost per hour in SectionCalculationService.
 */
return new class extends Migration
{
    private array $columns = ['maintenance_cost_per_hour', 'depreciation_cost_per_hour', 'lab_misc_cost_per_hour'];

    public function up(): void
    {
        if (! Schema::hasTable('production_work_center_sections')) {
            return;
        }

        Schema::table('production_work_center_sections', function (Blueprint $table) {
            foreach ($this->columns as $column) {
                if (! Schema::hasColumn('production_work_center_sections', $column)) {
                    $table->decimal($column, 12, 4)->default(0);
                }
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('production_work_center_sections')) {
            return;
        }

        foreach ($this->columns as $column) {
            if (Schema::hasColumn('production_work_center_sections', $column)) {
                Schema::table('production_work_center_sections', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
