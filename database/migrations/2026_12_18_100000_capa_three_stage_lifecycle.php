<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_capas', function (Blueprint $table) {
            if (!Schema::hasColumn('production_capas', 'filled_by')) {
                $table->unsignedBigInteger('filled_by')->nullable()->after('raised_by');
            }
            if (!Schema::hasColumn('production_capas', 'filled_at')) {
                $table->timestamp('filled_at')->nullable()->after('filled_by');
            }
            if (!Schema::hasColumn('production_capas', 'disposition_outcome')) {
                $table->string('disposition_outcome', 40)->nullable()->after('effectiveness_review');
            }
            if (!Schema::hasColumn('production_capas', 'disposition_notes')) {
                $table->text('disposition_notes')->nullable()->after('disposition_outcome');
            }
        });

        // Existing 'active' CAPAs already have 5 Whys + actions filled at creation time → Stage 2 ('filled').
        DB::table('production_capas')
            ->where('status', 'active')
            ->update(['status' => 'filled']);
    }

    public function down(): void
    {
        DB::table('production_capas')
            ->whereIn('status', ['open', 'filled'])
            ->update(['status' => 'active']);

        Schema::table('production_capas', function (Blueprint $table) {
            foreach (['filled_by', 'filled_at', 'disposition_outcome', 'disposition_notes'] as $col) {
                if (Schema::hasColumn('production_capas', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
