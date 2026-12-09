<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tank_dip_checks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('tank_id')->index();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->date('checked_on');
            $table->decimal('dip_mm', 12, 2)->nullable();
            $table->decimal('temperature_c', 8, 2)->nullable();
            $table->decimal('density', 10, 6)->nullable();
            $table->decimal('volume_m3', 12, 4)->nullable();
            $table->decimal('dip_mt', 12, 4);
            $table->decimal('book_mt', 12, 4);
            $table->decimal('difference_mt', 12, 4);
            $table->decimal('tolerance_mt', 12, 4);
            $table->string('status', 30)->default('within_tolerance'); // within_tolerance | breach | approved
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tank_dip_checks');
    }
};
