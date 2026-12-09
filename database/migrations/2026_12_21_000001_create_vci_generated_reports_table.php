<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vci_generated_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('report_code', 20)->index();
            $table->string('report_name');
            $table->string('module', 60);
            $table->string('period_key', 20)->index(); // e.g. 2026-10, 2026-11
            $table->string('period_label', 80);
            $table->json('parameters')->nullable();
            $table->longText('report_payload');
            $table->string('pdf_path')->nullable();
            $table->string('xlsx_path')->nullable();
            $table->string('csv_path')->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->string('generated_by', 120)->default('System');
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'report_code', 'period_key'], 'vci_gen_rep_tenant_code_period_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vci_generated_reports');
    }
};
