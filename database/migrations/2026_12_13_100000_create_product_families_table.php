<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Product families: the list of families (code + name). A product belongs to a family through products.family (= the family code),
     * which the Product Families screen sets. Families already on products (from the mineral seeder) are copied into the table
     * so they show on the screen without re-seeding.
     */
    public function up(): void
    {
        if (! Schema::hasTable('product_families')) {
            Schema::create('product_families', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->string('code', 60);
                $table->string('name');
                $table->timestamps();

                $table->unique(['tenant_id', 'code']);
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'family')) {
            $seen = [];
            $now = now();
            foreach (DB::table('products')->whereNotNull('family')->where('family', '!=', '')->where('family', '!=', 'PB-GENERIC')->orderBy('id')->get(['tenant_id', 'family', 'name']) as $p) {
                $key = $p->tenant_id.'|'.$p->family;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                if (DB::table('product_families')->where('tenant_id', $p->tenant_id)->where('code', $p->family)->exists()) {
                    continue;
                }
                DB::table('product_families')->insert([
                    'tenant_id' => $p->tenant_id,
                    'code' => $p->family,
                    'name' => $p->family === 'PB' ? 'Packing bags' : (trim(preg_replace('/\s*\([^)]*\)\s*$/', '', (string) $p->name)) ?: $p->family),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_families');
    }
};
