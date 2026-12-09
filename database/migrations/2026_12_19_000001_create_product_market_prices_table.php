<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly market price per joint product (per MT, base money). Entered per week (week_start = Monday), approved by the
 * managing director. The approved price is the "sales value at split-off" used to share the joint cost of a production run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_market_prices')) {
            return;
        }

        Schema::create('product_market_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->date('week_start');                                  // the Monday of the week
            $table->decimal('price', 16, 4);                             // base money, per MT
            $table->string('status', 12)->default('pending');            // pending | approved | rejected
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('entered_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'product_id', 'week_start'], 'product_market_prices_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_market_prices');
    }
};
