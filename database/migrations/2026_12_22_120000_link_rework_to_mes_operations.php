<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_order_operations', function (Blueprint $table) {
            if (!Schema::hasColumn('production_order_operations', 'rework_order_id')) {
                $table->foreignId('rework_order_id')
                    ->nullable()
                    ->after('production_order_id')
                    ->constrained('production_rework_orders')
                    ->nullOnDelete();
                $table->index(['tenant_id', 'rework_order_id'], 'po_ops_tenant_rework_idx');
            }
            if (!Schema::hasColumn('production_order_operations', 'labor_rate_per_minute')) {
                $table->decimal('labor_rate_per_minute', 14, 4)->nullable()->after('section_manual_production_id');
            }
            if (!Schema::hasColumn('production_order_operations', 'machine_rate_per_minute')) {
                $table->decimal('machine_rate_per_minute', 14, 4)->nullable()->after('labor_rate_per_minute');
            }
            if (!Schema::hasColumn('production_order_operations', 'overhead_rate_per_hour')) {
                $table->decimal('overhead_rate_per_hour', 14, 4)->nullable()->after('machine_rate_per_minute');
            }
        });

        Schema::table('production_schedule_operations', function (Blueprint $table) {
            if (!Schema::hasColumn('production_schedule_operations', 'rework_order_id')) {
                $table->foreignId('rework_order_id')
                    ->nullable()
                    ->after('production_order_operation_id')
                    ->constrained('production_rework_orders')
                    ->nullOnDelete();
                $table->index(['tenant_id', 'rework_order_id'], 'pso_tenant_rework_idx');
            }

            // Unscheduled rework operations have no schedule and no planned start/finish window
            $table->unsignedBigInteger('production_schedule_id')->nullable()->change();
            $table->dateTime('planned_start')->nullable()->change();
            $table->dateTime('planned_finish')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('production_schedule_operations', function (Blueprint $table) {
            if (Schema::hasColumn('production_schedule_operations', 'rework_order_id')) {
                $table->dropForeign(['rework_order_id']);
                $table->dropIndex('pso_tenant_rework_idx');
                $table->dropColumn('rework_order_id');
            }
            // Note: nullable changes are intentionally left relaxed in down() to avoid failing on existing rework rows
        });

        Schema::table('production_order_operations', function (Blueprint $table) {
            if (Schema::hasColumn('production_order_operations', 'rework_order_id')) {
                $table->dropForeign(['rework_order_id']);
                $table->dropIndex('po_ops_tenant_rework_idx');
                $table->dropColumn('rework_order_id');
            }
            foreach (['labor_rate_per_minute', 'machine_rate_per_minute', 'overhead_rate_per_hour'] as $col) {
                if (Schema::hasColumn('production_order_operations', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
