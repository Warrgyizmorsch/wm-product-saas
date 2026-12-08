<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional "payable ledger" (tracker item 21): the ledger a vendor bill is credited to, when it is not Trade payables.
 * VCI books transporter freight on "Freight payable". Empty = Trade payables, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['vendor_bills', 'landed_cost_expenses'] as $table) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, 'payable_account_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->unsignedBigInteger('payable_account_id')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['vendor_bills', 'landed_cost_expenses'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'payable_account_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('payable_account_id');
                });
            }
        }
    }
};
