<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $tables = [
            'stock_transactions',
            'product_warehouse_stocks',
            'batches',
            'serial_numbers',
        ];

        foreach ($tables as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'warehouse_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['warehouse_id']);
                $table->foreign('warehouse_id')
                    ->references('id')
                    ->on('warehouses')
                    ->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $tables = [
            'stock_transactions',
            'product_warehouse_stocks',
            'batches',
            'serial_numbers',
        ];

        foreach ($tables as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'warehouse_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['warehouse_id']);
                $table->foreign('warehouse_id')
                    ->references('id')
                    ->on('warehouses')
                    ->cascadeOnDelete();
            });
        }
    }
};
