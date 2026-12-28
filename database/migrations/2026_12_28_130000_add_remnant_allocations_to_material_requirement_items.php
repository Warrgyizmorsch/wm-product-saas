<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_requirement_items', function (Blueprint $table) {
            if (!Schema::hasColumn('material_requirement_items', 'remnant_allocations')) {
                $table->json('remnant_allocations')->nullable()->after('quantity_reserved');
            }
        });
    }

    public function down(): void
    {
        Schema::table('material_requirement_items', function (Blueprint $table) {
            if (Schema::hasColumn('material_requirement_items', 'remnant_allocations')) {
                $table->dropColumn('remnant_allocations');
            }
        });
    }
};
