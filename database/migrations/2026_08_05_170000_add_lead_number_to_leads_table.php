<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('leads', 'lead_number')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->string('lead_number', 50)->nullable()->after('tenant_id')->index();
            });
        }

        // Backfill tenant-wise lead numbers for existing leads
        $tenants = DB::table('leads')->select('tenant_id')->distinct()->pluck('tenant_id');
        foreach ($tenants as $tenantId) {
            $leads = DB::table('leads')->where('tenant_id', $tenantId)->orderBy('id', 'asc')->get();
            $seq = 1;
            foreach ($leads as $lead) {
                if (empty($lead->lead_number)) {
                    $year = $lead->created_at ? date('Y', strtotime((string) $lead->created_at)) : date('Y');
                    DB::table('leads')->where('id', $lead->id)->update([
                        'lead_number' => 'LD-' . $year . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
                    ]);
                }
                $seq++;
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('leads', 'lead_number')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->dropColumn('lead_number');
            });
        }
    }
};
