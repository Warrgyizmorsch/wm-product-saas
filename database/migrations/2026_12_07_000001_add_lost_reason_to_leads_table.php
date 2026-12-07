<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VCI PDF 4.1 / SAL-01: a lead that is lost must carry a loss reason (LD-006 "lost to a competitor at 35,200").
 * Deals already keep their own close_reason; this gives the lead the same, split into a reason from a fixed list
 * and a free-text note, plus the date it was lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('leads')) {
            return;
        }

        Schema::table('leads', function (Blueprint $table) {
            if (!Schema::hasColumn('leads', 'lost_reason')) {
                $table->string('lost_reason', 100)->nullable()->after('status');
            }
            if (!Schema::hasColumn('leads', 'lost_notes')) {
                $table->text('lost_notes')->nullable()->after('lost_reason');
            }
            if (!Schema::hasColumn('leads', 'lost_at')) {
                $table->timestamp('lost_at')->nullable()->after('lost_notes');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('leads')) {
            return;
        }

        Schema::table('leads', function (Blueprint $table) {
            foreach (['lost_at', 'lost_notes', 'lost_reason'] as $column) {
                if (Schema::hasColumn('leads', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
