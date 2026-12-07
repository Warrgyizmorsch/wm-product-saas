<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quotation approval by discount: which role must approve (set from the tenant's approval matrix when the
 * quotation is saved), the discount % that decided it, and who approved it and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            if (! Schema::hasColumn('quotations', 'approval_role')) {
                $table->string('approval_role', 100)->nullable()->after('status');
            }
            if (! Schema::hasColumn('quotations', 'approval_discount_percent')) {
                $table->decimal('approval_discount_percent', 8, 4)->nullable()->after('approval_role');
            }
            if (! Schema::hasColumn('quotations', 'approved_by')) {
                $table->unsignedBigInteger('approved_by')->nullable()->after('approval_discount_percent');
            }
            if (! Schema::hasColumn('quotations', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approved_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            foreach (['approved_at', 'approved_by', 'approval_discount_percent', 'approval_role'] as $column) {
                if (Schema::hasColumn('quotations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
