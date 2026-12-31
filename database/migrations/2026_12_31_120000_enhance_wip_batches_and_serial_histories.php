<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('production_serial_batch_histories')) {
            Schema::create('production_serial_batch_histories', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('psbh_tenant_idx');
                $table->unsignedBigInteger('production_order_id')->index('psbh_order_idx');
                $table->unsignedBigInteger('production_order_operation_id')->nullable()->index('psbh_op_idx');
                $table->unsignedBigInteger('production_serial_number_id')->index('psbh_serial_idx');
                $table->unsignedBigInteger('from_batch_id')->nullable()->index('psbh_from_batch_idx');
                $table->unsignedBigInteger('to_batch_id')->nullable()->index('psbh_to_batch_idx');
                $table->decimal('quantity', 14, 4)->default(1.0000);
                $table->string('reason', 32); // auto_create | merge | split | swap
                $table->unsignedBigInteger('moved_by')->nullable();
                $table->timestamp('moved_at')->useCurrent();
                $table->text('remarks')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('production_serial_numbers') && !Schema::hasColumn('production_serial_numbers', 'quantity')) {
            Schema::table('production_serial_numbers', function (Blueprint $table) {
                $table->decimal('quantity', 14, 4)->default(1.0000)->after('serial_number');
            });
        }

        if (Schema::hasTable('production_batches')) {
            Schema::table('production_batches', function (Blueprint $table) {
                if (!Schema::hasColumn('production_batches', 'carried_good_qty')) {
                    $table->decimal('carried_good_qty', 14, 4)->default(0.0000)->after('actual_quantity');
                }
                if (!Schema::hasColumn('production_batches', 'carried_scrap_qty')) {
                    $table->decimal('carried_scrap_qty', 14, 4)->default(0.0000)->after('carried_good_qty');
                }
                if (!Schema::hasColumn('production_batches', 'carried_rework_qty')) {
                    $table->decimal('carried_rework_qty', 14, 4)->default(0.0000)->after('carried_scrap_qty');
                }
                if (!Schema::hasColumn('production_batches', 'carried_rejected_qty')) {
                    $table->decimal('carried_rejected_qty', 14, 4)->default(0.0000)->after('carried_rework_qty');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_serial_batch_histories');

        if (Schema::hasTable('production_serial_numbers') && Schema::hasColumn('production_serial_numbers', 'quantity')) {
            Schema::table('production_serial_numbers', function (Blueprint $table) {
                $table->dropColumn('quantity');
            });
        }

        if (Schema::hasTable('production_batches')) {
            Schema::table('production_batches', function (Blueprint $table) {
                $cols = array_filter(
                    ['carried_good_qty', 'carried_scrap_qty', 'carried_rework_qty', 'carried_rejected_qty'],
                    fn (string $c) => Schema::hasColumn('production_batches', $c)
                );
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
