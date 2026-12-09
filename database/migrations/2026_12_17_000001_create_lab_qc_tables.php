<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laboratory QC (VCI PDF 6.4, QC-02, QC-03, LIMS): lab samples with their readings, the Certificate of Analysis, and the release status
 * of inventory batches (quarantine -> released; dispatch of a quarantined batch is blocked).
 *
 *  - batches.release_status    released (default: every existing batch) | quarantine (production output until its CoA is released)
 *  - production_lab_samples    one sample: material, batch, tank, instrument, retain date, result and disposition
 *  - production_lab_sample_results  one reading of a sample against a quality plan parameter (a distillation range has two: IBP, FBP)
 *  - production_coas           the released certificate (numbered CoA-yymm-nnn), results as they were on release
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('batches', 'release_status')) {
            Schema::table('batches', function (Blueprint $table) {
                $table->string('release_status', 12)->default('released')->after('available_qty')->index();
                $table->dateTime('released_at')->nullable()->after('release_status');
            });
        }

        if (!Schema::hasTable('production_lab_samples')) {
            Schema::create('production_lab_samples', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('sample_number', 30);
                $table->string('sample_type', 12);                       // in_process | release
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('quality_plan_id')->nullable();
                $table->unsignedBigInteger('production_order_id')->nullable()->index();
                $table->unsignedBigInteger('production_batch_id')->nullable()->index();
                $table->unsignedBigInteger('tank_id')->nullable();
                $table->unsignedBigInteger('machine_id')->nullable();   // the instrument: result entry blocks when its calibration is overdue
                $table->decimal('quantity_mt', 16, 4)->nullable();      // the quantity the sample stands for
                $table->dateTime('sampled_at');
                $table->unsignedBigInteger('sampled_by')->nullable();
                $table->date('retain_until')->nullable();               // retain sample kept 90 days
                $table->string('status', 12)->default('open');          // open | resulted
                $table->string('result', 10)->nullable();               // passed | failed
                $table->dateTime('tested_at')->nullable();
                $table->unsignedBigInteger('tested_by')->nullable();
                $table->string('action', 255)->nullable();
                $table->string('disposition', 60)->nullable();
                $table->text('remarks')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'sample_number']);
            });
        }

        if (!Schema::hasTable('production_lab_sample_results')) {
            Schema::create('production_lab_sample_results', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('sample_id')->index();
                $table->unsignedBigInteger('parameter_id')->nullable();
                $table->string('parameter_name', 120);
                $table->string('label', 20)->nullable();                 // IBP / FBP of a distillation range
                $table->decimal('value', 16, 4);
                $table->decimal('spec_min', 16, 4)->nullable();
                $table->decimal('spec_max', 16, 4)->nullable();
                $table->string('outcome', 6);                            // pass | fail
                $table->boolean('calculated')->default(false);           // worked out from the parent batches (weighted average)
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('production_coas')) {
            Schema::create('production_coas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('coa_number', 30);
                $table->unsignedBigInteger('sample_id')->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('production_batch_id')->nullable()->index();
                $table->string('batch_number', 60)->nullable();
                $table->json('lines');                                   // parameter, label, value, spec text, outcome
                $table->string('status', 10)->default('released');
                $table->dateTime('released_at');
                $table->unsignedBigInteger('signed_by')->nullable();
                $table->date('retain_until')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'coa_number']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_coas');
        Schema::dropIfExists('production_lab_sample_results');
        Schema::dropIfExists('production_lab_samples');
        if (Schema::hasColumn('batches', 'release_status')) {
            Schema::table('batches', function (Blueprint $table) {
                $table->dropColumn(['release_status', 'released_at']);
            });
        }
    }
};
