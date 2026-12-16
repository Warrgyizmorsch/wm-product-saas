<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('production_operation_time_logs')) {
            return;
        }

        Schema::table('production_operation_time_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('production_operation_time_logs', 'root_log_id')) {
                $table->unsignedBigInteger('root_log_id')->nullable()->after('id')->index('potl_root_log_idx');
            }
            if (!Schema::hasColumn('production_operation_time_logs', 'parent_log_id')) {
                $table->unsignedBigInteger('parent_log_id')->nullable()->after('root_log_id')->index('potl_parent_log_idx');
            }
            if (!Schema::hasColumn('production_operation_time_logs', 'superseded_by_log_id')) {
                $table->unsignedBigInteger('superseded_by_log_id')->nullable()->after('parent_log_id')->index('potl_superseded_idx');
            }
            if (!Schema::hasColumn('production_operation_time_logs', 'previous_occurred_at')) {
                $table->timestamp('previous_occurred_at')->nullable()->after('occurred_at');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('production_operation_time_logs')) {
            return;
        }

        Schema::table('production_operation_time_logs', function (Blueprint $table) {
            foreach (['potl_root_log_idx', 'potl_parent_log_idx', 'potl_superseded_idx'] as $idx) {
                try {
                    $table->dropIndex($idx);
                } catch (\Throwable $e) {
                    // Ignore if already absent
                }
            }

            $cols = array_values(array_filter(
                ['root_log_id', 'parent_log_id', 'superseded_by_log_id', 'previous_occurred_at'],
                fn (string $col) => Schema::hasColumn('production_operation_time_logs', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
