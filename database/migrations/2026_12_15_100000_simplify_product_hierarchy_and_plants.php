<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'is_family_head')) {
                    $table->boolean('is_family_head')->default(false);
                }
                if (! Schema::hasColumn('products', 'bag_size_kg')) {
                    $table->decimal('bag_size_kg', 12, 4)->nullable();
                }
                if (! Schema::hasColumn('products', 'bag_product_id')) {
                    $table->unsignedBigInteger('bag_product_id')->nullable();
                    $table->index(['tenant_id', 'bag_product_id'], 'products_tenant_bag_product_idx');
                }
            });
        }

        if (Schema::hasTable('production_machines')) {
            Schema::table('production_machines', function (Blueprint $table) {
                if (! Schema::hasColumn('production_machines', 'default_warehouse_id')) {
                    $table->unsignedBigInteger('default_warehouse_id')->nullable();
                }
            });
        }

        if (Schema::hasTable('sales_order_items')) {
            Schema::table('sales_order_items', function (Blueprint $table) {
                if (! Schema::hasColumn('sales_order_items', 'produced_qty')) {
                    $table->decimal('produced_qty', 14, 4)->default(0);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (Schema::hasColumn('products', 'bag_product_id')) {
                    try {
                        $table->dropIndex('products_tenant_bag_product_idx');
                    } catch (\Throwable) {
                    }
                    $table->dropColumn('bag_product_id');
                }
                if (Schema::hasColumn('products', 'bag_size_kg')) {
                    $table->dropColumn('bag_size_kg');
                }
                if (Schema::hasColumn('products', 'is_family_head')) {
                    $table->dropColumn('is_family_head');
                }
            });
        }

        if (Schema::hasTable('production_machines') && Schema::hasColumn('production_machines', 'default_warehouse_id')) {
            Schema::table('production_machines', function (Blueprint $table) {
                $table->dropColumn('default_warehouse_id');
            });
        }

        if (Schema::hasTable('sales_order_items') && Schema::hasColumn('sales_order_items', 'produced_qty')) {
            Schema::table('sales_order_items', function (Blueprint $table) {
                $table->dropColumn('produced_qty');
            });
        }
    }
};
