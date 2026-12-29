<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Products: expiry flag & continuous UOM serial sizing (Option C4)
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'track_expiry')) {
                $table->boolean('track_expiry')->default(false)->after('track_batch');
            }
            if (!Schema::hasColumn('products', 'serial_sizing_mode')) {
                $table->string('serial_sizing_mode', 20)->nullable()->after('track_expiry');
            }
            if (!Schema::hasColumn('products', 'qty_per_serial')) {
                $table->decimal('qty_per_serial', 12, 4)->nullable()->after('serial_sizing_mode');
            }
        });

        // 2. Inventory serial_numbers: qty balance & nullable mfg/expiry dates
        Schema::table('serial_numbers', function (Blueprint $table) {
            if (!Schema::hasColumn('serial_numbers', 'initial_quantity')) {
                $table->decimal('initial_quantity', 12, 4)->default(1.0000)->after('purchase_rate');
            }
            if (!Schema::hasColumn('serial_numbers', 'current_quantity')) {
                $table->decimal('current_quantity', 12, 4)->default(1.0000)->after('initial_quantity');
            }
            if (!Schema::hasColumn('serial_numbers', 'manufacturing_date')) {
                $table->date('manufacturing_date')->nullable()->after('current_quantity');
            }
            if (!Schema::hasColumn('serial_numbers', 'expiry_date')) {
                $table->date('expiry_date')->nullable()->after('manufacturing_date');
            }
        });

        if (Schema::hasColumn('serial_numbers', 'initial_quantity') && Schema::hasColumn('serial_numbers', 'current_quantity')) {
            DB::statement("UPDATE serial_numbers SET initial_quantity = 1.0000, current_quantity = CASE WHEN status IN ('Sold','Consumed','Unavailable','Scrapped') THEN 0.0000 ELSE 1.0000 END WHERE initial_quantity = 1.0000 AND current_quantity = 1.0000 AND status IN ('Sold','Consumed','Unavailable','Scrapped')");
        }

        // 3. Normalized partial serial cuts (warehouse cuts — zero metadata copies, zero grandchildren)
        if (!Schema::hasTable('serial_number_cuts')) {
            Schema::create('serial_number_cuts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->foreignId('serial_number_id')->constrained('serial_numbers')->cascadeOnDelete();
                $table->string('cut_code', 191);
                $table->decimal('quantity', 12, 4);
                $table->string('reference_type', 64);
                $table->unsignedBigInteger('reference_id');
                $table->foreignId('stock_transaction_id_out')->nullable()->constrained('stock_transactions')->nullOnDelete();
                $table->string('status', 32)->default('Consumed');
                $table->timestamps();

                $table->unique(['tenant_id', 'cut_code'], 'snc_tenant_cut_code_unique');
                $table->index(['reference_type', 'reference_id'], 'snc_ref_idx');
            });
        }

        // 4. inventory_remnants: link shop-floor offcuts back to parent inventory serial
        Schema::table('inventory_remnants', function (Blueprint $table) {
            if (!Schema::hasColumn('inventory_remnants', 'source_serial_number_id')) {
                $table->foreignId('source_serial_number_id')->nullable()->after('parent_remnant_id')->constrained('serial_numbers')->nullOnDelete();
            }
        });

        // 5. production_order_issues: track issued serial numbers & remnant origin
        Schema::table('production_order_issues', function (Blueprint $table) {
            if (!Schema::hasColumn('production_order_issues', 'serial_numbers')) {
                $table->json('serial_numbers')->nullable()->after('inventory_batch_id');
            }
            if (!Schema::hasColumn('production_order_issues', 'remnant_id')) {
                $table->foreignId('remnant_id')->nullable()->after('serial_numbers')->constrained('inventory_remnants')->nullOnDelete();
            }
        });

        // 6. production_serial_numbers: current operation pointer (ultra-thin Option C)
        Schema::table('production_serial_numbers', function (Blueprint $table) {
            if (!Schema::hasColumn('production_serial_numbers', 'current_operation_id')) {
                $table->foreignId('current_operation_id')->nullable()->after('batch_id')->constrained('production_order_operations')->nullOnDelete();
            }
        });

        // 7. Source tracking on material extras & scraps
        Schema::table('production_order_material_extras', function (Blueprint $table) {
            if (!Schema::hasColumn('production_order_material_extras', 'inventory_batch_id')) {
                $table->foreignId('inventory_batch_id')->nullable()->after('production_batch_id')->constrained('batches')->nullOnDelete();
            }
            if (!Schema::hasColumn('production_order_material_extras', 'serial_number_id')) {
                $table->foreignId('serial_number_id')->nullable()->after('inventory_batch_id')->constrained('serial_numbers')->nullOnDelete();
            }
            if (!Schema::hasColumn('production_order_material_extras', 'remnant_id')) {
                $table->foreignId('remnant_id')->nullable()->after('serial_number_id')->constrained('inventory_remnants')->nullOnDelete();
            }
            if (!Schema::hasColumn('production_order_material_extras', 'production_serial_number_id')) {
                $table->unsignedBigInteger('production_serial_number_id')->nullable()->after('remnant_id');
                $table->foreign('production_serial_number_id', 'pome_prod_sn_fk')->references('id')->on('production_serial_numbers')->nullOnDelete();
            }
        });

        Schema::table('production_order_scraps', function (Blueprint $table) {
            if (!Schema::hasColumn('production_order_scraps', 'inventory_batch_id')) {
                $table->foreignId('inventory_batch_id')->nullable()->after('production_batch_id')->constrained('batches')->nullOnDelete();
            }
            if (!Schema::hasColumn('production_order_scraps', 'serial_number_id')) {
                $table->foreignId('serial_number_id')->nullable()->after('inventory_batch_id')->constrained('serial_numbers')->nullOnDelete();
            }
            if (!Schema::hasColumn('production_order_scraps', 'remnant_id')) {
                $table->foreignId('remnant_id')->nullable()->after('serial_number_id')->constrained('inventory_remnants')->nullOnDelete();
            }
            if (!Schema::hasColumn('production_order_scraps', 'production_serial_number_id')) {
                $table->unsignedBigInteger('production_serial_number_id')->nullable()->after('remnant_id');
                $table->foreign('production_serial_number_id', 'pos_prod_sn_fk')->references('id')->on('production_serial_numbers')->nullOnDelete();
            }
        });

        // 8. Per-operation raw-material & WIP consumption ledger (Option 2 batch-first)
        if (!Schema::hasTable('production_operation_material_consumptions')) {
            Schema::create('production_operation_material_consumptions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('production_order_id');
                $table->unsignedBigInteger('operation_id');
                $table->unsignedBigInteger('progress_log_id')->nullable();
                $table->unsignedBigInteger('production_batch_id')->nullable();
                $table->unsignedBigInteger('product_id');
                $table->decimal('quantity', 12, 4);
                $table->string('source_type', 32); // inventory_batch|serial_number|serial_cut|remnant|production_batch|production_serial|untracked
                $table->unsignedBigInteger('source_id')->nullable();
                $table->boolean('is_auto_fifo')->default(true);
                $table->string('consumption_type', 24)->default('standard'); // standard|extra|rework
                $table->timestamps();

                $table->foreign('production_order_id', 'pomc_order_fk')->references('id')->on('production_orders')->cascadeOnDelete();
                $table->foreign('operation_id', 'pomc_op_fk')->references('id')->on('production_order_operations')->cascadeOnDelete();
                $table->foreign('progress_log_id', 'pomc_log_fk')->references('id')->on('production_order_progress_logs')->nullOnDelete();
                $table->foreign('production_batch_id', 'pomc_batch_fk')->references('id')->on('production_batches')->nullOnDelete();
                $table->foreign('product_id', 'pomc_prod_fk')->references('id')->on('products')->cascadeOnDelete();

                $table->index(['tenant_id', 'production_order_id', 'product_id'], 'pomc_order_prod_idx');
                $table->index(['source_type', 'source_id'], 'pomc_source_idx');
            });
        }

        // 9. Thin pivot tables for multi-batch / multi-serial QC & NCR (D5)
        if (!Schema::hasTable('production_quality_inspection_batches')) {
            Schema::create('production_quality_inspection_batches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('inspection_id');
                $table->unsignedBigInteger('batch_id');
                $table->decimal('quantity', 12, 4)->default(0);
                $table->timestamps();

                $table->foreign('inspection_id', 'pqib_insp_fk')->references('id')->on('production_quality_inspections')->cascadeOnDelete();
                $table->foreign('batch_id', 'pqib_batch_fk')->references('id')->on('production_batches')->cascadeOnDelete();
                $table->unique(['inspection_id', 'batch_id'], 'pqib_insp_batch_unique');
            });
        }

        if (!Schema::hasTable('production_quality_inspection_serials')) {
            Schema::create('production_quality_inspection_serials', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('inspection_id');
                $table->unsignedBigInteger('production_serial_number_id')->nullable();
                $table->unsignedBigInteger('inventory_serial_number_id')->nullable();
                $table->timestamps();

                $table->foreign('inspection_id', 'pqis_insp_fk')->references('id')->on('production_quality_inspections')->cascadeOnDelete();
                $table->foreign('production_serial_number_id', 'pqis_prod_sn_fk')->references('id')->on('production_serial_numbers')->nullOnDelete();
                $table->foreign('inventory_serial_number_id', 'pqis_inv_sn_fk')->references('id')->on('serial_numbers')->nullOnDelete();
                $table->index(['inspection_id'], 'pqis_insp_idx');
            });
        }

        if (!Schema::hasTable('production_ncr_batches')) {
            Schema::create('production_ncr_batches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('ncr_id');
                $table->unsignedBigInteger('batch_id');
                $table->decimal('quantity', 12, 4)->default(0);
                $table->timestamps();

                $table->foreign('ncr_id', 'pncrb_ncr_fk')->references('id')->on('production_ncrs')->cascadeOnDelete();
                $table->foreign('batch_id', 'pncrb_batch_fk')->references('id')->on('production_batches')->cascadeOnDelete();
                $table->unique(['ncr_id', 'batch_id'], 'pncrb_ncr_batch_unique');
            });
        }

        if (!Schema::hasTable('production_ncr_serials')) {
            Schema::create('production_ncr_serials', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('ncr_id');
                $table->unsignedBigInteger('production_serial_number_id')->nullable();
                $table->unsignedBigInteger('inventory_serial_number_id')->nullable();
                $table->timestamps();

                $table->foreign('ncr_id', 'pncrs_ncr_fk')->references('id')->on('production_ncrs')->cascadeOnDelete();
                $table->foreign('production_serial_number_id', 'pncrs_prod_sn_fk')->references('id')->on('production_serial_numbers')->nullOnDelete();
                $table->foreign('inventory_serial_number_id', 'pncrs_inv_sn_fk')->references('id')->on('serial_numbers')->nullOnDelete();
                $table->index(['ncr_id'], 'pncrs_ncr_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_ncr_serials');
        Schema::dropIfExists('production_ncr_batches');
        Schema::dropIfExists('production_quality_inspection_serials');
        Schema::dropIfExists('production_quality_inspection_batches');
        Schema::dropIfExists('production_operation_material_consumptions');

        Schema::table('production_order_scraps', function (Blueprint $table) {
            foreach (['production_serial_number_id', 'remnant_id', 'serial_number_id', 'inventory_batch_id'] as $col) {
                if (Schema::hasColumn('production_order_scraps', $col)) {
                    $table->dropConstrainedForeignId($col);
                }
            }
        });

        Schema::table('production_order_material_extras', function (Blueprint $table) {
            foreach (['production_serial_number_id', 'remnant_id', 'serial_number_id', 'inventory_batch_id'] as $col) {
                if (Schema::hasColumn('production_order_material_extras', $col)) {
                    $table->dropConstrainedForeignId($col);
                }
            }
        });

        Schema::table('production_serial_numbers', function (Blueprint $table) {
            if (Schema::hasColumn('production_serial_numbers', 'current_operation_id')) {
                $table->dropConstrainedForeignId('current_operation_id');
            }
        });

        Schema::table('production_order_issues', function (Blueprint $table) {
            if (Schema::hasColumn('production_order_issues', 'remnant_id')) {
                $table->dropConstrainedForeignId('remnant_id');
            }
            if (Schema::hasColumn('production_order_issues', 'serial_numbers')) {
                $table->dropColumn('serial_numbers');
            }
        });

        Schema::table('inventory_remnants', function (Blueprint $table) {
            if (Schema::hasColumn('inventory_remnants', 'source_serial_number_id')) {
                $table->dropConstrainedForeignId('source_serial_number_id');
            }
        });

        Schema::dropIfExists('serial_number_cuts');

        Schema::table('serial_numbers', function (Blueprint $table) {
            foreach (['expiry_date', 'manufacturing_date', 'current_quantity', 'initial_quantity'] as $col) {
                if (Schema::hasColumn('serial_numbers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('products', function (Blueprint $table) {
            foreach (['qty_per_serial', 'serial_sizing_mode', 'track_expiry'] as $col) {
                if (Schema::hasColumn('products', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
