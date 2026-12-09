<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor rating cards are kept as snapshots: every run adds its own rows instead of replacing the month's row.
 * run_type: monthly = the month-end card (first run of a finished month, frozen), rerun = a later run of a finished
 * month, interim = a run of the month still going on. run_key groups the rows of one run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('vendor_ratings')) {
            return;
        }

        Schema::table('vendor_ratings', function (Blueprint $table) {
            if (!Schema::hasColumn('vendor_ratings', 'run_type')) {
                $table->string('run_type', 10)->default('monthly')->after('period_month');
                $table->string('run_key', 40)->nullable()->after('run_type')->index();
                $table->date('period_start')->nullable()->after('run_key');
                $table->date('period_end')->nullable()->after('period_start');
            }
        });

        Schema::table('vendor_ratings', function (Blueprint $table) {
            $table->dropUnique('vendor_ratings_unique');
            $table->index(['tenant_id', 'vendor_id', 'period_month'], 'vendor_ratings_lookup');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('vendor_ratings') || !Schema::hasColumn('vendor_ratings', 'run_type')) {
            return;
        }

        Schema::table('vendor_ratings', function (Blueprint $table) {
            $table->dropIndex('vendor_ratings_lookup');
            $table->dropIndex(['run_key']);
            $table->dropColumn(['run_type', 'run_key', 'period_start', 'period_end']);
        });
        // The unique key is not restored: snapshots of one month may exist by now.
    }
};
