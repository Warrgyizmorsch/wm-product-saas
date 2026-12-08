<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A vendor bill made from the purchase order before any receipt (tracker item 20). The flag marks it as covering the whole
 * order: its first GRN is linked to it, later GRNs of the same PO are not billed again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vendor_bills') && !Schema::hasColumn('vendor_bills', 'is_po_bill')) {
            Schema::table('vendor_bills', function (Blueprint $table) {
                $table->boolean('is_po_bill')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('vendor_bills') && Schema::hasColumn('vendor_bills', 'is_po_bill')) {
            Schema::table('vendor_bills', function (Blueprint $table) {
                $table->dropColumn('is_po_bill');
            });
        }
    }
};
