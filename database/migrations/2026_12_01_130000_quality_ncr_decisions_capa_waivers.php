<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QU-04 / QU-05 / QU-06 (docs/quality_rework_scrap_map_2026-12-01.md §8):
 *  - production_ncr_decisions: what was decided on an NCR, part by part (rework / scrap / use as is), so one NCR of 10 can
 *    be 6 rework + 4 scrap and stays open until every unit is decided; a failed rework sends its units back to the NCR.
 *  - a rework order carries its own quantity, operation, batch, type, place (in-house / vendor) and instructions.
 *  - a CAPA is raised from an NCR by someone (raised_by); owner and target date are no longer asked.
 *  - a deviation waiver is for one QC plan with a start and an expiry date; type and max quantity go.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('production_ncr_decisions')) {
            Schema::create('production_ncr_decisions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('ncr_id');
                $table->foreign('ncr_id', 'pncrd_ncr_fk')->references('id')->on('production_ncrs')->cascadeOnDelete();
                $table->string('decision', 20); // rework | scrap | use_as_is
                $table->decimal('quantity', 15, 4);
                $table->string('status', 20)->default('active'); // active | failed (a failed rework: its units are back on the NCR)
                $table->unsignedBigInteger('rework_order_id')->nullable();
                $table->unsignedBigInteger('order_scrap_id')->nullable();
                $table->unsignedBigInteger('deviation_id')->nullable();
                $table->text('reason')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'ncr_id']);
                $table->index('rework_order_id');
                $table->index('deviation_id');
            });
        }

        Schema::table('production_rework_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('production_rework_orders', 'production_order_operation_id')) {
                $table->unsignedBigInteger('production_order_operation_id')->nullable()->after('original_production_order_id');
            }
            if (!Schema::hasColumn('production_rework_orders', 'batch_id')) {
                $table->unsignedBigInteger('batch_id')->nullable()->after('production_order_operation_id');
            }
            if (!Schema::hasColumn('production_rework_orders', 'quantity')) {
                $table->decimal('quantity', 15, 4)->nullable()->after('batch_id');
            }
            if (!Schema::hasColumn('production_rework_orders', 'rework_type')) {
                $table->string('rework_type', 30)->nullable()->after('quantity'); // reprocess | repair | re_machining | re_coating
            }
            if (!Schema::hasColumn('production_rework_orders', 'rework_location')) {
                $table->string('rework_location', 20)->nullable()->after('rework_type'); // in_house | vendor
            }
            if (!Schema::hasColumn('production_rework_orders', 'instructions')) {
                $table->text('instructions')->nullable()->after('rework_location');
            }
        });

        Schema::table('production_order_reworks', function (Blueprint $table) {
            if (!Schema::hasColumn('production_order_reworks', 'rework_order_id')) {
                $table->unsignedBigInteger('rework_order_id')->nullable()->after('production_batch_id');
                $table->index('rework_order_id');
            }
        });

        Schema::table('production_capas', function (Blueprint $table) {
            if (!Schema::hasColumn('production_capas', 'raised_by')) {
                $table->unsignedBigInteger('raised_by')->nullable()->after('ncr_id');
            }
            $table->unsignedBigInteger('action_owner_id')->nullable()->change();
        });

        Schema::table('production_deviations', function (Blueprint $table) {
            if (!Schema::hasColumn('production_deviations', 'quality_plan_id')) {
                $table->unsignedBigInteger('quality_plan_id')->nullable()->after('deviation_number');
                $table->index('quality_plan_id');
            }
            if (!Schema::hasColumn('production_deviations', 'start_date')) {
                $table->date('start_date')->nullable()->after('description');
            }
        });

        // W-7: the old deviations (type based, no QC plan) were test data — kept as deleted records
        DB::table('production_deviations')->whereNull('quality_plan_id')->whereNull('deleted_at')->update(['deleted_at' => now()]);

        Schema::table('production_deviations', function (Blueprint $table) {
            foreach (['type', 'expiration_quantity'] as $col) {
                if (Schema::hasColumn('production_deviations', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_deviations', function (Blueprint $table) {
            if (!Schema::hasColumn('production_deviations', 'type')) {
                $table->string('type')->default('temporary');
            }
            if (!Schema::hasColumn('production_deviations', 'expiration_quantity')) {
                $table->decimal('expiration_quantity', 10, 2)->nullable();
            }
            foreach (['start_date', 'quality_plan_id'] as $col) {
                if (Schema::hasColumn('production_deviations', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('production_capas', function (Blueprint $table) {
            if (Schema::hasColumn('production_capas', 'raised_by')) {
                $table->dropColumn('raised_by');
            }
        });

        Schema::table('production_order_reworks', function (Blueprint $table) {
            if (Schema::hasColumn('production_order_reworks', 'rework_order_id')) {
                $table->dropIndex(['rework_order_id']);
                $table->dropColumn('rework_order_id');
            }
        });

        Schema::table('production_rework_orders', function (Blueprint $table) {
            foreach (['instructions', 'rework_location', 'rework_type', 'quantity', 'batch_id', 'production_order_operation_id'] as $col) {
                if (Schema::hasColumn('production_rework_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('production_ncr_decisions');
    }
};
