<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('production_operation_time_logs')) {
            Schema::create('production_operation_time_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();

                $table->foreignId('production_order_id')
                    ->constrained('production_orders', indexName: 'potl_order_fk')
                    ->cascadeOnDelete();

                $table->foreignId('production_order_operation_id')
                    ->constrained('production_order_operations', indexName: 'potl_order_op_fk')
                    ->cascadeOnDelete();

                $table->foreignId('production_schedule_operation_id')
                    ->nullable()
                    ->constrained('production_schedule_operations', indexName: 'potl_sched_op_fk')
                    ->nullOnDelete();

                $table->foreignId('production_wip_id')
                    ->nullable()
                    ->constrained('production_wips', indexName: 'potl_wip_fk')
                    ->nullOnDelete();

                $table->unsignedBigInteger('machine_id')->nullable()->index();
                $table->unsignedBigInteger('operator_id')->nullable()->index();
                $table->unsignedBigInteger('shift_id')->nullable()->index();

                $table->string('event_type', 40);
                $table->string('source_category', 30)->default('user_action');

                $table->timestamp('occurred_at')->useCurrent();
                $table->timestamp('logged_at')->useCurrent();
                $table->integer('duration_seconds')->nullable();
                $table->decimal('quantity_produced', 12, 4)->default(0);
                $table->boolean('is_overtime')->default(false);
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(
                    ['tenant_id', 'production_order_operation_id', 'occurred_at'],
                    'potl_tenant_op_occurred_idx'
                );
                $table->index(
                    ['production_wip_id', 'occurred_at'],
                    'potl_wip_occurred_idx'
                );
            });
        }

        if (Schema::hasTable('production_schedule_operations')) {
            $hasShiftCode = Schema::hasColumn('production_schedule_operations', 'shift_code');

            Schema::table('production_schedule_operations', function (Blueprint $table) use ($hasShiftCode) {
                if (!Schema::hasColumn('production_schedule_operations', 'active_shift_id')) {
                    $col = $table->unsignedBigInteger('active_shift_id')->nullable();
                    if ($hasShiftCode) {
                        $col->after('shift_code');
                    }
                }
                if (!Schema::hasColumn('production_schedule_operations', 'shift_warning_snoozed_until')) {
                    $table->timestamp('shift_warning_snoozed_until')->nullable()->after('active_shift_id');
                }
                if (!Schema::hasColumn('production_schedule_operations', 'auto_pause_at')) {
                    $table->timestamp('auto_pause_at')->nullable()->after('shift_warning_snoozed_until');
                }
                if (!Schema::hasColumn('production_schedule_operations', 'is_overtime')) {
                    $table->boolean('is_overtime')->default(false)->after('auto_pause_at');
                }
                if (!Schema::hasColumn('production_schedule_operations', 'overtime_started_at')) {
                    $table->timestamp('overtime_started_at')->nullable()->after('is_overtime');
                }
                if (!Schema::hasColumn('production_schedule_operations', 'exact_close_warned_at')) {
                    $table->timestamp('exact_close_warned_at')->nullable()->after('overtime_started_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('production_schedule_operations')) {
            $columns = [
                'active_shift_id',
                'shift_warning_snoozed_until',
                'auto_pause_at',
                'is_overtime',
                'overtime_started_at',
                'exact_close_warned_at',
            ];

            $existing = array_values(array_filter(
                $columns,
                fn (string $col) => Schema::hasColumn('production_schedule_operations', $col)
            ));

            if (!empty($existing)) {
                Schema::table('production_schedule_operations', function (Blueprint $table) use ($existing) {
                    $table->dropColumn($existing);
                });
            }
        }

        Schema::dropIfExists('production_operation_time_logs');
    }
};
