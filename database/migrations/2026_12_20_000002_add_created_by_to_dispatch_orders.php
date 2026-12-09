<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// DispatchOrderService writes dispatch_orders.created_by, but no earlier migration created the column.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dispatch_orders') && ! Schema::hasColumn('dispatch_orders', 'created_by')) {
            Schema::table('dispatch_orders', function (Blueprint $table) {
                $table->unsignedBigInteger('created_by')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('dispatch_orders', 'created_by')) {
            Schema::table('dispatch_orders', function (Blueprint $table) {
                $table->dropColumn('created_by');
            });
        }
    }
};
