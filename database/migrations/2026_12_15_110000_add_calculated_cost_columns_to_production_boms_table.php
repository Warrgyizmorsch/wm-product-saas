<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('production_boms')) {
            return;
        }

        Schema::table('production_boms', function (Blueprint $table) {
            if (!Schema::hasColumn('production_boms', 'calculated_material_cost')) {
                $table->decimal('calculated_material_cost', 14, 4)->nullable()->after('warning_reason');
            }
            if (!Schema::hasColumn('production_boms', 'calculated_routing_cost')) {
                $table->decimal('calculated_routing_cost', 14, 4)->nullable()->after('calculated_material_cost');
            }
            if (!Schema::hasColumn('production_boms', 'calculated_overhead_cost')) {
                $table->decimal('calculated_overhead_cost', 14, 4)->nullable()->after('calculated_routing_cost');
            }
            if (!Schema::hasColumn('production_boms', 'calculated_total_cost')) {
                $table->decimal('calculated_total_cost', 14, 4)->nullable()->after('calculated_overhead_cost');
            }
            if (!Schema::hasColumn('production_boms', 'calculated_unit_cost')) {
                $table->decimal('calculated_unit_cost', 14, 4)->nullable()->after('calculated_total_cost');
            }
            if (!Schema::hasColumn('production_boms', 'cost_calculated_at')) {
                $table->dateTime('cost_calculated_at')->nullable()->after('calculated_unit_cost');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('production_boms')) {
            return;
        }

        $columns = [
            'calculated_material_cost',
            'calculated_routing_cost',
            'calculated_overhead_cost',
            'calculated_total_cost',
            'calculated_unit_cost',
            'cost_calculated_at',
        ];
        $existing = array_values(array_filter($columns, fn (string $col) => Schema::hasColumn('production_boms', $col)));

        if (!empty($existing)) {
            Schema::table('production_boms', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }
};
