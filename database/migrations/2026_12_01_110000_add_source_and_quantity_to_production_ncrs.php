<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QU-03 (docs/quality_management_audit_2026-12-01.md): an NCR says where it came from (operation QC, final QC or
 * manual) and how many units it covers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_ncrs', function (Blueprint $table) {
            if (!Schema::hasColumn('production_ncrs', 'source')) {
                $table->string('source', 20)->nullable()->after('category'); // operation_qc | final_qc | manual
            }
            if (!Schema::hasColumn('production_ncrs', 'quantity')) {
                $table->decimal('quantity', 15, 4)->nullable()->after('source');
            }
        });

        // Existing rows: source and quantity from the linked inspection where there is one; final QC NCRs by number
        $rows = DB::table('production_ncrs as n')
            ->leftJoin('production_quality_inspections as i', 'i.id', '=', 'n.quality_inspection_id')
            ->whereNull('n.source')
            ->get(['n.id', 'n.ncr_number', 'n.quality_inspection_id', 'i.stage', 'i.failed_qty']);

        foreach ($rows as $row) {
            $source = null;
            if (str_starts_with((string) $row->ncr_number, 'NCR-FQ-') || $row->stage === 'final') {
                $source = 'final_qc';
            } elseif ($row->quality_inspection_id) {
                $source = 'operation_qc';
            }

            DB::table('production_ncrs')->where('id', $row->id)->update([
                'source' => $source,
                'quantity' => $row->failed_qty !== null && (float) $row->failed_qty > 0 ? $row->failed_qty : null,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('production_ncrs', function (Blueprint $table) {
            foreach (['quantity', 'source'] as $col) {
                if (Schema::hasColumn('production_ncrs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
