<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DCS / SCADA data layer (VCI PDF 6.3, 11, S14, PRD-04). The ERP keeps hourly aggregates, totalizer readings and alarm events,
 * never raw seconds. Data is keyed in by hand for now (a historian file or gateway can fill the same tables later).
 *
 *  - production_dcs_tags        the instrument list: unit, normal band, alarm limits, calibration correction factor
 *  - production_dcs_readings    one value per tag per hour, with quality Good / Bad / Substituted
 *  - production_dcs_totalizers  cumulative counter snapshots of a flow meter (FT-101: 118,420.0 on 18 Oct 00:00)
 *  - production_dcs_alarms      alarm events (TI-201 372 C for 2 min); an alarm never changes a posted quantity
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('production_dcs_tags')) {
            Schema::create('production_dcs_tags', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('machine_id')->nullable()->index();   // the instrument loaded as a machine
                $table->unsignedBigInteger('product_id')->nullable()->index();   // product a flow meter measures (feed or output)
                $table->string('code', 30);
                $table->string('name', 150);
                $table->string('parameter', 20);                                 // feed_flow | product_flow | temperature | pressure | level
                $table->string('unit', 20);
                $table->decimal('normal_min', 14, 4)->nullable();
                $table->decimal('normal_max', 14, 4)->nullable();
                $table->decimal('alarm_low', 14, 4)->nullable();
                $table->decimal('alarm_high', 14, 4)->nullable();
                $table->boolean('is_flow')->default(false);                       // hourly value is MT/h, so the hour value is also the MT of that hour
                $table->boolean('in_hourly_sheet')->default(true);                // shown on the hourly entry form
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->decimal('correction_factor', 8, 6)->default(1);          // flow meter calibration factor (0.998 from 24 Oct)
                $table->date('correction_effective_from')->nullable();
                $table->text('erp_use')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'code']);
            });
        }

        if (!Schema::hasTable('production_dcs_readings')) {
            Schema::create('production_dcs_readings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('tag_id')->index();
                $table->unsignedBigInteger('production_order_id')->nullable()->index();
                $table->string('run_reference', 40)->nullable()->index();         // CT-2610-01
                $table->dateTime('reading_at');                                   // start of the hour
                $table->decimal('value', 14, 4)->nullable();                      // null while the record is missing (quality Bad)
                $table->string('quality', 12)->default('good');                   // good | bad | substituted
                $table->string('source', 12)->default('manual');                  // manual | import | substituted
                $table->string('original_quality', 12)->nullable();               // quality before a substitution (bad)
                $table->string('reason_code', 30)->nullable();                    // COMM-LOSS ... (substitution only)
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('entered_by')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();            // supervisor approval of a substitution
                $table->dateTime('approved_at')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'tag_id', 'reading_at'], 'dcs_reading_tag_hour_unique');
                $table->index(['tenant_id', 'run_reference', 'reading_at'], 'dcs_reading_run_hour_idx');
            });
        }

        if (!Schema::hasTable('production_dcs_totalizers')) {
            Schema::create('production_dcs_totalizers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('tag_id')->index();
                $table->string('run_reference', 40)->nullable()->index();
                $table->dateTime('reading_at');
                $table->decimal('value', 16, 4);
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('entered_by')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'tag_id', 'reading_at'], 'dcs_totalizer_tag_time_unique');
            });
        }

        if (!Schema::hasTable('production_dcs_alarms')) {
            Schema::create('production_dcs_alarms', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('tag_id')->index();
                $table->unsignedBigInteger('production_order_id')->nullable()->index();
                $table->string('run_reference', 40)->nullable()->index();
                $table->dateTime('alarm_at');
                $table->unsignedInteger('duration_minutes')->default(0);
                $table->string('alarm_type', 10)->default('high');                // high | low
                $table->decimal('value', 14, 4)->nullable();
                $table->decimal('limit_value', 14, 4)->nullable();
                $table->string('severity', 10)->default('warning');               // info | warning | critical
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('event_timeline_id')->nullable();      // the row written to the production event log
                $table->unsignedBigInteger('entered_by')->nullable();
                $table->unsignedBigInteger('acknowledged_by')->nullable();
                $table->dateTime('acknowledged_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'alarm_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_dcs_alarms');
        Schema::dropIfExists('production_dcs_totalizers');
        Schema::dropIfExists('production_dcs_readings');
        Schema::dropIfExists('production_dcs_tags');
    }
};
