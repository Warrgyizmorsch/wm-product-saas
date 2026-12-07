<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tanks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->decimal('capacity_mt', 14, 4)->nullable();
            $table->string('typical_temperature', 50)->nullable(); // text on purpose: T-201 is "Ambient"
            $table->decimal('strapping_factor', 12, 6)->nullable(); // m3 per mm of dip
            $table->decimal('min_dip_mm', 10, 2)->nullable();
            $table->decimal('max_dip_mm', 10, 2)->nullable(); // high-level alarm
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete(); // current content, one at a time
            $table->text('notes')->nullable(); // content, licence limit, anything else
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'warehouse_id']);
        });

        if (Schema::hasTable('stock_transactions') && ! Schema::hasColumn('stock_transactions', 'tank_id')) {
            Schema::table('stock_transactions', function (Blueprint $table) {
                $table->foreignId('tank_id')->nullable()->after('warehouse_id')->constrained('tanks')->restrictOnDelete();
            });
        }

        if (Schema::hasTable('stock_adjustment_items') && ! Schema::hasColumn('stock_adjustment_items', 'tank_id')) {
            Schema::table('stock_adjustment_items', function (Blueprint $table) {
                $table->foreignId('tank_id')->nullable()->constrained('tanks')->restrictOnDelete();
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'density_d20')) {
                    $table->decimal('density_d20', 8, 5)->nullable(); // density at 20 C
                }
                if (! Schema::hasColumn('products', 'density_k')) {
                    $table->decimal('density_k', 10, 6)->nullable(); // k per C
                }
                if (! Schema::hasColumn('products', 'operating_temperature')) {
                    $table->decimal('operating_temperature', 6, 2)->nullable(); // C, default for dip calculator
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'density_d20')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn(['density_d20', 'density_k', 'operating_temperature']);
            });
        }

        if (Schema::hasColumn('stock_adjustment_items', 'tank_id')) {
            Schema::table('stock_adjustment_items', function (Blueprint $table) {
                $table->dropConstrainedForeignId('tank_id');
            });
        }

        if (Schema::hasColumn('stock_transactions', 'tank_id')) {
            Schema::table('stock_transactions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('tank_id');
            });
        }

        Schema::dropIfExists('tanks');
    }
};
