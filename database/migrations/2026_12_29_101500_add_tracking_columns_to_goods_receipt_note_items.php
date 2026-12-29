<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipt_note_items', function (Blueprint $table) {
            if (!Schema::hasColumn('goods_receipt_note_items', 'batch_number')) {
                $table->string('batch_number', 191)->nullable()->after('remarks');
            }
            if (!Schema::hasColumn('goods_receipt_note_items', 'serial_numbers')) {
                $table->json('serial_numbers')->nullable()->after('batch_number');
            }
            if (!Schema::hasColumn('goods_receipt_note_items', 'manufacturing_date')) {
                $table->date('manufacturing_date')->nullable()->after('serial_numbers');
            }
            if (!Schema::hasColumn('goods_receipt_note_items', 'expiry_date')) {
                $table->date('expiry_date')->nullable()->after('manufacturing_date');
            }
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipt_note_items', function (Blueprint $table) {
            foreach (['expiry_date', 'manufacturing_date', 'serial_numbers', 'batch_number'] as $col) {
                if (Schema::hasColumn('goods_receipt_note_items', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
