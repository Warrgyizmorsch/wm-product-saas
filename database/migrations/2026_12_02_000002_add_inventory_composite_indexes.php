<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_transactions')) {
            Schema::table('stock_transactions', function (Blueprint $table) {
                $table->index(['tenant_id', 'created_at'], 'stock_transactions_tenant_created_at_idx');
            });
        }

        if (Schema::hasTable('batches')) {
            Schema::table('batches', function (Blueprint $table) {
                $table->index(['tenant_id', 'expiry_date'], 'batches_tenant_expiry_date_idx');
            });
        }

        if (Schema::hasTable('serial_numbers')) {
            Schema::table('serial_numbers', function (Blueprint $table) {
                $table->index(['tenant_id', 'serial_number'], 'serial_numbers_tenant_serial_idx');
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                $table->index(['tenant_id', 'status'], 'products_tenant_status_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('stock_transactions')) {
            Schema::table('stock_transactions', function (Blueprint $table) {
                $table->dropIndex('stock_transactions_tenant_created_at_idx');
            });
        }

        if (Schema::hasTable('batches')) {
            Schema::table('batches', function (Blueprint $table) {
                $table->dropIndex('batches_tenant_expiry_date_idx');
            });
        }

        if (Schema::hasTable('serial_numbers')) {
            Schema::table('serial_numbers', function (Blueprint $table) {
                $table->dropIndex('serial_numbers_tenant_serial_idx');
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex('products_tenant_status_idx');
            });
        }
    }
};
