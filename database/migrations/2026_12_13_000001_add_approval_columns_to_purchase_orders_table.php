<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase order approval by amount: which role must approve (set from the tenant's approval matrix when the
 * order is saved), the order value that decided it, and who approved it and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_orders', 'approval_role')) {
                $table->string('approval_role', 100)->nullable()->after('status');
            }
            if (! Schema::hasColumn('purchase_orders', 'approval_amount')) {
                $table->decimal('approval_amount', 15, 2)->nullable()->after('approval_role');
            }
            if (! Schema::hasColumn('purchase_orders', 'approved_by')) {
                $table->unsignedBigInteger('approved_by')->nullable()->after('approval_amount');
            }
            if (! Schema::hasColumn('purchase_orders', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approved_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            foreach (['approved_at', 'approved_by', 'approval_amount', 'approval_role'] as $column) {
                if (Schema::hasColumn('purchase_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
