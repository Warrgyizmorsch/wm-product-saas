<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (Schema::hasTable('landed_cost_receipts')) {
            if ($driver === 'mysql') {
                foreach (['landed_cost_receipts_goods_receipt_note_id_foreign'] as $fk) {
                    $exists = DB::selectOne(
                        'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = "FOREIGN KEY"',
                        ['landed_cost_receipts', $fk]
                    );
                    if ($exists) {
                        Schema::table('landed_cost_receipts', fn (Blueprint $t) => $t->dropForeign($fk));
                    }
                }
            }

            Schema::table('landed_cost_receipts', function (Blueprint $table) use ($driver) {
                if ($driver !== 'sqlite' && Schema::hasColumn('landed_cost_receipts', 'goods_receipt_note_id')) {
                    $table->unsignedBigInteger('goods_receipt_note_id')->nullable()->change();
                } elseif ($driver === 'sqlite' && Schema::hasColumn('landed_cost_receipts', 'goods_receipt_note_id')) {
                    $table->dropForeign(['goods_receipt_note_id']);
                    $table->unsignedBigInteger('goods_receipt_note_id')->nullable()->change();
                }
                if (! Schema::hasColumn('landed_cost_receipts', 'vendor_bill_id')) {
                    $table->unsignedBigInteger('vendor_bill_id')->nullable()->after('goods_receipt_note_id')->index();
                }
            });
        }

        if (Schema::hasTable('landed_cost_items')) {
            if ($driver === 'mysql') {
                foreach ([
                    'landed_cost_items_goods_receipt_note_id_foreign',
                    'landed_cost_items_goods_receipt_note_item_id_foreign',
                ] as $fk) {
                    $exists = DB::selectOne(
                        'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = "FOREIGN KEY"',
                        ['landed_cost_items', $fk]
                    );
                    if ($exists) {
                        Schema::table('landed_cost_items', fn (Blueprint $t) => $t->dropForeign($fk));
                    }
                }
            }

            Schema::table('landed_cost_items', function (Blueprint $table) use ($driver) {
                if (Schema::hasColumn('landed_cost_items', 'goods_receipt_note_id')) {
                    if ($driver === 'sqlite') {
                        $table->dropForeign(['goods_receipt_note_id']);
                    }
                    $table->unsignedBigInteger('goods_receipt_note_id')->nullable()->change();
                }
                if (Schema::hasColumn('landed_cost_items', 'goods_receipt_note_item_id')) {
                    if ($driver === 'sqlite') {
                        $table->dropForeign(['goods_receipt_note_item_id']);
                    }
                    $table->unsignedBigInteger('goods_receipt_note_item_id')->nullable()->change();
                }
                if (! Schema::hasColumn('landed_cost_items', 'vendor_bill_id')) {
                    $table->unsignedBigInteger('vendor_bill_id')->nullable()->after('goods_receipt_note_item_id')->index();
                }
                if (! Schema::hasColumn('landed_cost_items', 'vendor_bill_item_id')) {
                    $table->unsignedBigInteger('vendor_bill_item_id')->nullable()->after('vendor_bill_id')->index();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('landed_cost_items')) {
            Schema::table('landed_cost_items', function (Blueprint $table) {
                if (Schema::hasColumn('landed_cost_items', 'vendor_bill_item_id')) {
                    $table->dropColumn('vendor_bill_item_id');
                }
                if (Schema::hasColumn('landed_cost_items', 'vendor_bill_id')) {
                    $table->dropColumn('vendor_bill_id');
                }
            });
        }

        if (Schema::hasTable('landed_cost_receipts') && Schema::hasColumn('landed_cost_receipts', 'vendor_bill_id')) {
            Schema::table('landed_cost_receipts', function (Blueprint $table) {
                $table->dropColumn('vendor_bill_id');
            });
        }
    }
};
