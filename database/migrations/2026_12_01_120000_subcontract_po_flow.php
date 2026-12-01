<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SF-6 (docs/production_ui_rules_review_2026-11-27.md, user 2026-12-01): subcontract PR / PO is back and a dispatch slip
 * is made only against the operation's approved PO.
 *  - purchase_requisition_items.production_order_operation_id — the PR line names its outsourced operation (re-added; it
 *    was dropped by 2026_11_28_100000_subcontract_simplification)
 *  - delivery_challans.purchase_order_id / purchase_order_item_id — the PO line a dispatch slip was made against
 *  - production_subcontract_receipts.purchase_order_item_id — the PO line a receipt's GRN was written against (re-added)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purchase_requisition_items') && !Schema::hasColumn('purchase_requisition_items', 'production_order_operation_id')) {
            Schema::table('purchase_requisition_items', function (Blueprint $table) {
                $table->unsignedBigInteger('production_order_operation_id')->nullable();
                $table->index('production_order_operation_id', 'pri_prod_op_idx');
            });
        }

        if (Schema::hasTable('delivery_challans')) {
            Schema::table('delivery_challans', function (Blueprint $table) {
                if (!Schema::hasColumn('delivery_challans', 'purchase_order_id')) {
                    $table->unsignedBigInteger('purchase_order_id')->nullable();
                    $table->index('purchase_order_id', 'dc_po_idx');
                }
                if (!Schema::hasColumn('delivery_challans', 'purchase_order_item_id')) {
                    $table->unsignedBigInteger('purchase_order_item_id')->nullable();
                }
            });
        }

        if (Schema::hasTable('production_subcontract_receipts') && !Schema::hasColumn('production_subcontract_receipts', 'purchase_order_item_id')) {
            Schema::table('production_subcontract_receipts', function (Blueprint $table) {
                $table->unsignedBigInteger('purchase_order_item_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('production_subcontract_receipts', 'purchase_order_item_id')) {
            Schema::table('production_subcontract_receipts', function (Blueprint $table) {
                $table->dropColumn('purchase_order_item_id');
            });
        }

        if (Schema::hasTable('delivery_challans')) {
            Schema::table('delivery_challans', function (Blueprint $table) {
                if (Schema::hasColumn('delivery_challans', 'purchase_order_id')) {
                    $table->dropIndex('dc_po_idx');
                    $table->dropColumn('purchase_order_id');
                }
                if (Schema::hasColumn('delivery_challans', 'purchase_order_item_id')) {
                    $table->dropColumn('purchase_order_item_id');
                }
            });
        }

        if (Schema::hasColumn('purchase_requisition_items', 'production_order_operation_id')) {
            Schema::table('purchase_requisition_items', function (Blueprint $table) {
                $table->dropIndex('pri_prod_op_idx');
                $table->dropColumn('production_order_operation_id');
            });
        }
    }
};
