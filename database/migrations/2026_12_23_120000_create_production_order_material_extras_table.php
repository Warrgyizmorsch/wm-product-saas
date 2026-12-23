<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('production_order_material_extras')) {
            Schema::create('production_order_material_extras', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('production_order_id');
                $table->foreign('production_order_id', 'pome_order_fk')
                    ->references('id')->on('production_orders')->cascadeOnDelete();
                $table->unsignedBigInteger('production_order_operation_id');
                $table->foreign('production_order_operation_id', 'pome_op_fk')
                    ->references('id')->on('production_order_operations')->cascadeOnDelete();
                $table->unsignedBigInteger('production_batch_id')->nullable();
                $table->foreign('production_batch_id', 'pome_batch_fk')
                    ->references('id')->on('production_batches')->nullOnDelete();
                $table->unsignedBigInteger('product_id');
                $table->foreign('product_id', 'pome_product_fk')
                    ->references('id')->on('products')->restrictOnDelete();
                $table->decimal('quantity', 14, 4);
                $table->string('reason', 500);
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->foreign('recorded_by', 'pome_user_fk')
                    ->references('id')->on('users')->nullOnDelete();
                $table->timestamp('recorded_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'production_order_operation_id', 'product_id'], 'pome_tenant_op_prod_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_order_material_extras');
    }
};
