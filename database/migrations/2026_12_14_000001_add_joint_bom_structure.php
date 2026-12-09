<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Joint BOM: one input run gives several outputs, each a yield percentage of the input (total exactly 100).
 *  - production_boms.bom_structure: 'routed' (the usual BOM) or 'joint'.
 *  - production_bom_outputs: the outputs of a joint BOM (product + yield %).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('production_boms') && ! Schema::hasColumn('production_boms', 'bom_structure')) {
            Schema::table('production_boms', function (Blueprint $table) {
                $table->string('bom_structure', 20)->default('routed');
            });
        }

        if (! Schema::hasTable('production_bom_outputs')) {
            Schema::create('production_bom_outputs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('bom_id')->constrained('production_boms')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products');
                $table->decimal('yield_percentage', 8, 4);
                $table->unsignedSmallInteger('sequence')->default(0);
                $table->timestamps();

                $table->unique(['bom_id', 'product_id']);
                $table->index(['tenant_id', 'bom_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_bom_outputs');

        if (Schema::hasTable('production_boms') && Schema::hasColumn('production_boms', 'bom_structure')) {
            Schema::table('production_boms', function (Blueprint $table) {
                $table->dropColumn('bom_structure');
            });
        }
    }
};
