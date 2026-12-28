<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scrap_disposals', function (Blueprint $table) {
            if (!Schema::hasColumn('scrap_disposals', 'dispatch_status')) {
                $table->string('dispatch_status', 32)->default('pending_pickup')->after('status')->index();
            }
            if (!Schema::hasColumn('scrap_disposals', 'dispatched_at')) {
                $table->timestamp('dispatched_at')->nullable()->after('dispatch_status');
            }
            if (!Schema::hasColumn('scrap_disposals', 'dispatched_by')) {
                $table->unsignedBigInteger('dispatched_by')->nullable()->after('dispatched_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('scrap_disposals', function (Blueprint $table) {
            $drops = [];
            foreach (['dispatch_status', 'dispatched_at', 'dispatched_by'] as $col) {
                if (Schema::hasColumn('scrap_disposals', $col)) {
                    $drops[] = $col;
                }
            }
            if (!empty($drops)) {
                $table->dropColumn($drops);
            }
        });
    }
};
