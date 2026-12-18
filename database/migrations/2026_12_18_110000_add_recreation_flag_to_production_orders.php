<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('production_orders', 'needs_recreation')) {
                $table->boolean('needs_recreation')->default(false)->after('status');
            }
            if (!Schema::hasColumn('production_orders', 'stopped_reason')) {
                $table->string('stopped_reason', 500)->nullable()->after('needs_recreation');
            }
        });
    }

    public function down(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            foreach (['needs_recreation', 'stopped_reason'] as $col) {
                if (Schema::hasColumn('production_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
