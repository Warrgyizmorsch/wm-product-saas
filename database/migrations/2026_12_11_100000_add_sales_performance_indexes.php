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
        ['table' => 'invoices', 'columns' => ['tenant_id', 'customer_id'], 'name' => 'invoices_tenant_customer_idx'],
        ['table' => 'invoices', 'columns' => ['tenant_id', 'status', 'created_at'], 'name' => 'invoices_tenant_status_created_idx'],
        ['table' => 'payment_allocations', 'columns' => ['invoice_id'], 'name' => 'payment_allocations_invoice_id_idx'],
        ['table' => 'payment_allocations', 'columns' => ['sales_order_id'], 'name' => 'payment_allocations_sales_order_id_idx'],
        ['table' => 'invoice_items', 'columns' => ['sales_order_item_id'], 'name' => 'invoice_items_so_item_id_idx'],
        ['table' => 'invoice_items', 'columns' => ['material_requirement_item_id'], 'name' => 'invoice_items_mr_item_id_idx'],
        ['table' => 'dispatch_order_items', 'columns' => ['product_id'], 'name' => 'dispatch_order_items_product_id_idx'],
        ['table' => 'sales_returns', 'columns' => ['tenant_id', 'customer_id'], 'name' => 'sales_returns_tenant_customer_idx'],
        ['table' => 'sales_returns', 'columns' => ['invoice_id'], 'name' => 'sales_returns_invoice_id_idx'],
        ['table' => 'sales_orders', 'columns' => ['tenant_id', 'status', 'created_at'], 'name' => 'sales_orders_tenant_status_created_idx'],
        ['table' => 'dispatch_orders', 'columns' => ['tenant_id', 'status', 'created_at'], 'name' => 'dispatch_orders_tenant_status_created_idx'],
        ['table' => 'customer_payments', 'columns' => ['tenant_id', 'status', 'created_at'], 'name' => 'customer_payments_tenant_status_created_idx'],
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
