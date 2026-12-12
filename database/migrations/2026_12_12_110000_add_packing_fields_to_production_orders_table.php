<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A packing order is a production order of type "packing" (same table, same operations / schedule / logs). It is shown on the
     * Packing orders screen only. It remembers the unpacked product and the production order it packs, the bag used, and the
     * WIP warehouse the unpacked kg and the bags are taken from when output is logged.
     */
    public function up(): void
    {
        if (! Schema::hasTable('production_orders')) {
            return;
        }

        Schema::table('production_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('production_orders', 'type')) {
                $table->string('type', 20)->default('production')->after('order_number');
                $table->index(['tenant_id', 'type']);
            }
            if (! Schema::hasColumn('production_orders', 'source_order_id')) {
                $table->unsignedBigInteger('source_order_id')->nullable()->after('type');
                $table->index('source_order_id');
            }
            if (! Schema::hasColumn('production_orders', 'packing_source_product_id')) {
                $table->unsignedBigInteger('packing_source_product_id')->nullable()->after('source_order_id');
            }
            if (! Schema::hasColumn('production_orders', 'packing_bag_product_id')) {
                $table->unsignedBigInteger('packing_bag_product_id')->nullable()->after('packing_source_product_id');
            }
            if (! Schema::hasColumn('production_orders', 'packing_warehouse_id')) {
                $table->unsignedBigInteger('packing_warehouse_id')->nullable()->after('packing_bag_product_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('production_orders')) {
            return;
        }

        Schema::table('production_orders', function (Blueprint $table) {
            foreach (['packing_warehouse_id', 'packing_bag_product_id', 'packing_source_product_id'] as $column) {
                if (Schema::hasColumn('production_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
            if (Schema::hasColumn('production_orders', 'source_order_id')) {
                $table->dropIndex(['source_order_id']);
                $table->dropColumn('source_order_id');
            }
            if (Schema::hasColumn('production_orders', 'type')) {
                $table->dropIndex(['tenant_id', 'type']);
                $table->dropColumn('type');
            }
        });
    }
};
