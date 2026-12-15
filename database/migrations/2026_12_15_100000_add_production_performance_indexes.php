<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, array{table: string, columns: array<int, string>, name: string}>
     */
    private array $indexes = [
        [
            'table' => 'production_order_operations',
            'columns' => ['tenant_id', 'status'],
            'name' => 'po_ops_tenant_status_idx',
        ],
        [
            'table' => 'production_orders',
            'columns' => ['tenant_id', 'status', 'deleted_at', 'created_at'],
            'name' => 'prod_orders_tenant_status_del_created_idx',
        ],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $idx) {
            if (!Schema::hasTable($idx['table']) || !Schema::hasColumns($idx['table'], $idx['columns'])) {
                continue;
            }
            if (Schema::hasIndex($idx['table'], $idx['name'])) {
                continue;
            }
            Schema::table($idx['table'], function (Blueprint $table) use ($idx) {
                $table->index($idx['columns'], $idx['name']);
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes) as $idx) {
            if (!Schema::hasTable($idx['table']) || !Schema::hasIndex($idx['table'], $idx['name'])) {
                continue;
            }
            Schema::table($idx['table'], function (Blueprint $table) use ($idx) {
                $table->dropIndex($idx['name']);
            });
        }
    }
};
