<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Replace static transfer_batch_quantity with percentage on routing & order operations
        Schema::table('production_routing_operations', function (Blueprint $table) {
            if (!Schema::hasColumn('production_routing_operations', 'transfer_batch_percent')) {
                $table->decimal('transfer_batch_percent', 6, 2)->nullable()->after('queue_threshold_enabled');
            }
            if (Schema::hasColumn('production_routing_operations', 'transfer_batch_quantity')) {
                $table->dropColumn('transfer_batch_quantity');
            }
        });

        Schema::table('production_order_operations', function (Blueprint $table) {
            if (!Schema::hasColumn('production_order_operations', 'transfer_batch_percent')) {
                $table->decimal('transfer_batch_percent', 6, 2)->nullable()->after('queue_threshold_enabled');
            }
            if (Schema::hasColumn('production_order_operations', 'transfer_batch_quantity')) {
                $table->dropColumn('transfer_batch_quantity');
            }
            if (!Schema::hasColumn('production_order_operations', 'reduced_qty')) {
                $table->decimal('reduced_qty', 15, 4)->default(0)->after('target_produced_qty');
            }
            if (!Schema::hasColumn('production_order_operations', 'replenish_qty')) {
                $table->decimal('replenish_qty', 15, 4)->default(0)->after('reduced_qty');
            }
            if (!Schema::hasColumn('production_order_operations', 'wip_source_operation_ids')) {
                $table->json('wip_source_operation_ids')->nullable()->after('uses_previous_op_output');
            }
        });

        // 2. Track reduced_qty on production_orders while preserving original quantity_ordered
        Schema::table('production_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('production_orders', 'reduced_qty')) {
                $table->decimal('reduced_qty', 15, 4)->default(0)->after('quantity_ordered');
            }
        });

        // 3. Explicit multi-source WIP map on BOMs: {routing_op_id: [source_routing_op_ids]}
        Schema::table('production_boms', function (Blueprint $table) {
            if (!Schema::hasColumn('production_boms', 'operation_wip_sources')) {
                $table->json('operation_wip_sources')->nullable()->after('operation_input_flags');
            }
        });

        // 4. Structured slip_type / line_type & issue -> requisition_slip_item FK
        Schema::table('production_requisition_slips', function (Blueprint $table) {
            if (!Schema::hasColumn('production_requisition_slips', 'slip_type')) {
                $table->string('slip_type', 32)->default('planned')->after('source_type');
                $table->index(['production_order_id', 'slip_type'], 'prs_order_slip_type_idx');
            }
        });

        Schema::table('production_requisition_slip_items', function (Blueprint $table) {
            if (!Schema::hasColumn('production_requisition_slip_items', 'line_type')) {
                $table->string('line_type', 32)->default('planned')->after('uom_id');
            }
        });

        Schema::table('production_order_issues', function (Blueprint $table) {
            if (!Schema::hasColumn('production_order_issues', 'requisition_slip_item_id')) {
                $table->unsignedBigInteger('requisition_slip_item_id')->nullable()->after('reservation_id');
                $table->foreign('requisition_slip_item_id', 'poi_req_slip_item_fk')
                    ->references('id')
                    ->on('production_requisition_slip_items')
                    ->nullOnDelete();
            }
        });

        // Backfill existing requisition slip types from legacy notes convention
        DB::table('production_requisition_slips')
            ->where('notes', 'like', 'Ad-hoc%')
            ->update(['slip_type' => 'ad_hoc']);
        DB::table('production_requisition_slips')
            ->where('notes', 'like', 'Operational Scrap Replacement%')
            ->update(['slip_type' => 'scrap_replacement']);
        DB::table('production_requisition_slip_items as i')
            ->join('production_requisition_slips as s', 's.id', '=', 'i.production_requisition_slip_id')
            ->update(['i.line_type' => DB::raw('s.slip_type')]);
    }

    public function down(): void
    {
        Schema::table('production_order_issues', function (Blueprint $table) {
            if (Schema::hasColumn('production_order_issues', 'requisition_slip_item_id')) {
                $table->dropForeign('poi_req_slip_item_fk');
                $table->dropColumn('requisition_slip_item_id');
            }
        });

        Schema::table('production_requisition_slip_items', function (Blueprint $table) {
            if (Schema::hasColumn('production_requisition_slip_items', 'line_type')) {
                $table->dropColumn('line_type');
            }
        });

        Schema::table('production_requisition_slips', function (Blueprint $table) {
            if (Schema::hasColumn('production_requisition_slips', 'slip_type')) {
                $table->dropIndex('prs_order_slip_type_idx');
                $table->dropColumn('slip_type');
            }
        });

        Schema::table('production_boms', function (Blueprint $table) {
            if (Schema::hasColumn('production_boms', 'operation_wip_sources')) {
                $table->dropColumn('operation_wip_sources');
            }
        });

        Schema::table('production_orders', function (Blueprint $table) {
            if (Schema::hasColumn('production_orders', 'reduced_qty')) {
                $table->dropColumn('reduced_qty');
            }
        });

        Schema::table('production_order_operations', function (Blueprint $table) {
            foreach (['wip_source_operation_ids', 'replenish_qty', 'reduced_qty', 'transfer_batch_percent'] as $col) {
                if (Schema::hasColumn('production_order_operations', $col)) {
                    $table->dropColumn($col);
                }
            }
            if (!Schema::hasColumn('production_order_operations', 'transfer_batch_quantity')) {
                $table->decimal('transfer_batch_quantity', 15, 4)->default(0)->after('queue_threshold_enabled');
            }
        });

        Schema::table('production_routing_operations', function (Blueprint $table) {
            if (Schema::hasColumn('production_routing_operations', 'transfer_batch_percent')) {
                $table->dropColumn('transfer_batch_percent');
            }
            if (!Schema::hasColumn('production_routing_operations', 'transfer_batch_quantity')) {
                $table->decimal('transfer_batch_quantity', 15, 4)->default(0)->after('queue_threshold_enabled');
            }
        });
    }
};
