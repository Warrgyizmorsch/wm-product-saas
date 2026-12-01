<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('production_ecos') && Schema::hasColumn('production_ecos', 'product_id')) {
            Schema::table('production_ecos', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('production_ecos') && Schema::hasColumn('production_ecos', 'product_id')) {
            Schema::table('production_ecos', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable(false)->change();
            });
        }
    }
};
