<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('qc_parameters')) {
            Schema::create('qc_parameters', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('name', 120);
                $table->string('type', 20)->default('range'); // range | pass_fail
                $table->string('unit', 40)->nullable();
                $table->decimal('min_value', 12, 4)->nullable();
                $table->decimal('max_value', 12, 4)->nullable();
                $table->integer('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->softDeletes();

                $table->index(['tenant_id', 'is_active', 'sort_order'], 'qc_params_tenant_active_sort_idx');
            });
        }

        if (! Schema::hasTable('qc_logs')) {
            Schema::create('qc_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->date('test_date')->index();
                $table->string('source_type', 20)->default('batch'); // batch | in_production
                $table->unsignedBigInteger('plant_production_entry_id')->nullable()->index();
                $table->string('batch_number', 64)->nullable()->index();
                $table->unsignedBigInteger('product_id')->nullable()->index();
                $table->unsignedBigInteger('plant_id')->nullable()->index();
                $table->string('entry_mode', 20)->default('hourly'); // hourly | shift | daily
                $table->json('parameter_ids');
                $table->string('inspector_name', 120)->nullable();
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('qc_log_rows')) {
            Schema::create('qc_log_rows', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('qc_log_id')->index();
                $table->integer('row_order')->default(0);
                $table->string('slot_label', 100);
                $table->unsignedBigInteger('shift_id')->nullable()->index();
                $table->string('remarks', 500)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('qc_log_values')) {
            Schema::create('qc_log_values', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('qc_log_row_id')->index();
                $table->unsignedBigInteger('qc_parameter_id')->index();
                $table->string('value', 100)->nullable();
                $table->boolean('is_passed')->nullable();
                $table->timestamps();

                $table->unique(['qc_log_row_id', 'qc_parameter_id'], 'qc_log_values_row_param_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('qc_log_values');
        Schema::dropIfExists('qc_log_rows');
        Schema::dropIfExists('qc_logs');
        Schema::dropIfExists('qc_parameters');
    }
};
