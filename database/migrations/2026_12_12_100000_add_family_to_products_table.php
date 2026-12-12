<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Product family: one key shared by the same material in several pack sizes (and its unpacked kg product), so the app can
     * suggest "another pack size of the same material" without matching on names. Free text, optional.
     */
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'family')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('family', 60)->nullable()->after('sku');
                $table->index(['tenant_id', 'family']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'family')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex(['tenant_id', 'family']);
                $table->dropColumn('family');
            });
        }
    }
};
