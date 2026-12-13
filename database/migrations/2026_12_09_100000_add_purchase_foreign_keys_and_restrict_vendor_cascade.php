<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BUG-PUR-MIG-01
 *
 *  A. vendor_bills.vendor_id / vendor_payments.vendor_id: ON DELETE CASCADE -> RESTRICT,
 *     so a hard delete of a vendor can never wipe AP bills / payment history.
 *  B. Adds the missing foreign keys on the core Purchase links (all RESTRICT, except
 *     purchase_requisition_items -> its parent requisition, which is a line table and cascades).
 *
 * Not touched on purpose: polymorphic columns (approval_reminders.remindable_id,
 * purchase_requisitions.source_id) and links into other modules (sales_order_id,
 * sales_order_item_id, asset_category_id, chart_of_account_id, transporter_id, user_id).
 *
 * The migration first looks for orphaned rows and STOPS with a list if it finds any;
 * it never deletes or edits data.
 */
return new class extends Migration
{
    /** [child table, column, parent table, on delete] */
    private function links(): array
    {
        return [
            ['purchase_orders', 'vendor_id', 'vendors', 'restrict'],
            ['purchase_orders', 'purchase_requisition_id', 'purchase_requisitions', 'restrict'],
            ['purchase_order_items', 'product_id', 'products', 'restrict'],

            ['goods_receipt_notes', 'purchase_order_id', 'purchase_orders', 'restrict'],
            ['goods_receipt_notes', 'vendor_id', 'vendors', 'restrict'],
            ['goods_receipt_notes', 'warehouse_id', 'warehouses', 'restrict'],
            ['goods_receipt_note_items', 'purchase_order_item_id', 'purchase_order_items', 'restrict'],
            ['goods_receipt_note_items', 'product_id', 'products', 'restrict'],

            ['purchase_returns', 'vendor_id', 'vendors', 'restrict'],
            ['purchase_returns', 'purchase_order_id', 'purchase_orders', 'restrict'],
            ['purchase_returns', 'goods_receipt_note_id', 'goods_receipt_notes', 'restrict'],
            ['purchase_returns', 'vendor_bill_id', 'vendor_bills', 'restrict'],
            ['purchase_return_items', 'goods_receipt_note_item_id', 'goods_receipt_note_items', 'restrict'],
            ['purchase_return_items', 'vendor_bill_item_id', 'vendor_bill_items', 'restrict'],

            ['purchase_requisition_items', 'purchase_requisition_id', 'purchase_requisitions', 'cascade'],
            ['purchase_requisition_items', 'product_id', 'products', 'restrict'],
            ['purchase_requisition_items', 'warehouse_id', 'warehouses', 'restrict'],

            ['purchase_rfqs', 'purchase_requisition_id', 'purchase_requisitions', 'restrict'],
            ['purchase_rfq_items', 'product_id', 'products', 'restrict'],
            ['purchase_rfq_vendors', 'vendor_id', 'vendors', 'restrict'],
            ['purchase_rfq_vendor_rates', 'product_id', 'products', 'restrict'],

            ['landed_cost_expenses', 'vendor_id', 'vendors', 'restrict'],
            ['landed_cost_expenses', 'vendor_bill_id', 'vendor_bills', 'restrict'],

            ['vendors', 'tds_section_id', 'tds_sections', 'restrict'],
            ['vendor_bills', 'tds_section_id', 'tds_sections', 'restrict'],
        ];
    }

    private function fkName(string $table, string $column): string
    {
        return "fk_{$table}_{$column}";
    }

    private function hasForeignOn(string $table, string $column): bool
    {
        foreach (Schema::getForeignKeys($table) as $fk) {
            if ($fk['columns'] === [$column]) {
                return true;
            }
        }

        return false;
    }

    private function usable(string $table, string $column, string $parent): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column) && Schema::hasTable($parent);
    }

    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // Pre-flight: refuse to run if any row points at a parent that does not exist.
        $orphans = [];
        foreach ($this->links() as [$table, $column, $parent, $rule]) {
            if (!$this->usable($table, $column, $parent) || $this->hasForeignOn($table, $column)) {
                continue;
            }

            $count = DB::table($table)
                ->whereNotNull($column)
                ->whereNotExists(function ($q) use ($table, $column, $parent) {
                    $q->select(DB::raw(1))->from($parent)->whereColumn("{$parent}.id", "{$table}.{$column}");
                })
                ->count();

            if ($count > 0) {
                $orphans[] = "{$table}.{$column} -> {$parent}.id : {$count} orphan row(s)";
            }
        }

        if ($orphans) {
            throw new RuntimeException(
                "Cannot add Purchase foreign keys; fix these orphaned rows first (nothing was changed):\n - "
                . implode("\n - ", $orphans)
            );
        }

        // A. vendor_bills / vendor_payments: cascade -> restrict.
        foreach (['vendor_bills', 'vendor_payments'] as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'vendor_id')) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) {
                $t->dropForeign(['vendor_id']);
                $t->foreign('vendor_id')->references('id')->on('vendors')->restrictOnDelete();
            });
        }

        // B. Missing foreign keys.
        foreach ($this->links() as [$table, $column, $parent, $rule]) {
            if (!$this->usable($table, $column, $parent) || $this->hasForeignOn($table, $column)) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) use ($table, $column, $parent, $rule) {
                $fk = $t->foreign($column, $this->fkName($table, $column))->references('id')->on($parent);
                $rule === 'cascade' ? $fk->cascadeOnDelete() : $fk->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        foreach ($this->links() as [$table, $column, $parent, $rule]) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
                continue;
            }

            foreach (Schema::getForeignKeys($table) as $fk) {
                if ($fk['name'] === $this->fkName($table, $column)) {
                    Schema::table($table, function (Blueprint $t) use ($table, $column) {
                        $t->dropForeign($this->fkName($table, $column));
                    });
                }
            }
        }

        foreach (['vendor_bills', 'vendor_payments'] as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'vendor_id')) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) {
                $t->dropForeign(['vendor_id']);
                $t->foreign('vendor_id')->references('id')->on('vendors')->cascadeOnDelete();
            });
        }
    }
};
