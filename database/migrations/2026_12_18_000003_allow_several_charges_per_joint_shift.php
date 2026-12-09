<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One shift can draw from more than one tank (the tar does not all sit in one tank), so a shift of a day may have several
 * charge rows, one per tank. The unique key on (order, date, shift) stopped that; it becomes a plain index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('production_joint_shift_logs')) {
            return;
        }

        Schema::table('production_joint_shift_logs', function (Blueprint $table) {
            $table->index(['tenant_id', 'production_order_id', 'shift_date', 'shift_code'], 'joint_shift_lookup');
        });
        Schema::table('production_joint_shift_logs', function (Blueprint $table) {
            $table->dropUnique('joint_shift_unique');
        });
    }

    public function down(): void
    {
        // the unique key is not put back: rows with two charges in one shift may exist
        if (Schema::hasTable('production_joint_shift_logs')) {
            Schema::table('production_joint_shift_logs', function (Blueprint $table) {
                $table->dropIndex('joint_shift_lookup');
            });
        }
    }
};
