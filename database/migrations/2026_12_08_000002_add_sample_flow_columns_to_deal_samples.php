<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sample flow: Requested -> Sent -> Accepted / Rejected.
 * - sent_on: the day the sample was marked as sent.
 * - quantity becomes optional: the VCI PDF says a sample was requested (LD-002, LD-007) without giving a quantity.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('deal_samples')) {
            return;
        }

        Schema::table('deal_samples', function (Blueprint $table) {
            if (! Schema::hasColumn('deal_samples', 'sent_on')) {
                $table->date('sent_on')->nullable()->after('requested_on');
            }
            $table->decimal('quantity', 14, 4)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('deal_samples') && Schema::hasColumn('deal_samples', 'sent_on')) {
            Schema::table('deal_samples', function (Blueprint $table) {
                $table->dropColumn('sent_on');
            });
        }
    }
};
