<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $documentTables = ['invoices', 'vendor_bills'];

    public function up(): void
    {
        foreach ($this->documentTables as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (! Schema::hasColumn($tableName, 'is_inter_company')) {
                    $table->boolean('is_inter_company')->default(false)->after('status');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_direction')) {
                    $table->string('inter_company_direction', 20)->nullable()->after('is_inter_company');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_source_type')) {
                    $table->string('inter_company_source_type', 30)->nullable()->after('inter_company_direction');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_source_id')) {
                    $table->unsignedBigInteger('inter_company_source_id')->nullable()->after('inter_company_source_type');
                    $table->index('inter_company_source_id');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_target_company_id')) {
                    $table->unsignedBigInteger('inter_company_target_company_id')->nullable()->after('inter_company_source_id');
                    $table->index('inter_company_target_company_id');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_target_company_name')) {
                    $table->string('inter_company_target_company_name')->nullable()->after('inter_company_target_company_id');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_target_branch_id')) {
                    $table->unsignedBigInteger('inter_company_target_branch_id')->nullable()->after('inter_company_target_company_name');
                    $table->index('inter_company_target_branch_id');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_linked_order_id')) {
                    $table->unsignedBigInteger('inter_company_linked_order_id')->nullable()->after('inter_company_target_branch_id');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_linked_order_number')) {
                    $table->string('inter_company_linked_order_number')->nullable()->after('inter_company_linked_order_id');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_status')) {
                    $table->string('inter_company_status', 40)->nullable()->after('inter_company_linked_order_number');
                }
                if (! Schema::hasColumn($tableName, 'inter_company_warning')) {
                    $table->text('inter_company_warning')->nullable()->after('inter_company_status');
                }
            });
        }

        if (Schema::hasTable('dispatch_orders') && ! Schema::hasColumn('dispatch_orders', 'inter_company_target_branch_id')) {
            Schema::table('dispatch_orders', function (Blueprint $table) {
                $table->unsignedBigInteger('inter_company_target_branch_id')->nullable()->after('invoice_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('dispatch_orders') && Schema::hasColumn('dispatch_orders', 'inter_company_target_branch_id')) {
            Schema::table('dispatch_orders', function (Blueprint $table) {
                $table->dropColumn('inter_company_target_branch_id');
            });
        }

        foreach ($this->documentTables as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $columns = [
                'is_inter_company',
                'inter_company_direction',
                'inter_company_source_type',
                'inter_company_source_id',
                'inter_company_target_company_id',
                'inter_company_target_company_name',
                'inter_company_target_branch_id',
                'inter_company_linked_order_id',
                'inter_company_linked_order_number',
                'inter_company_status',
                'inter_company_warning',
            ];

            $existing = array_values(array_filter($columns, fn (string $c) => Schema::hasColumn($tableName, $c)));
            if ($existing !== []) {
                Schema::table($tableName, function (Blueprint $table) use ($existing) {
                    $table->dropColumn($existing);
                });
            }
        }
    }
};
