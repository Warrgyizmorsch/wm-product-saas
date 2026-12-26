<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('scrap_stocks')) {
            Schema::create('scrap_stocks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('ss_tenant_idx');
                $table->unsignedBigInteger('company_id')->nullable()->index('ss_company_idx');
                $table->unsignedBigInteger('branch_id')->nullable()->index('ss_branch_idx');
                $table->string('scrap_code', 60);
                $table->unsignedBigInteger('product_id')->index('ss_product_idx');
                $table->unsignedBigInteger('uom_id')->nullable();
                $table->string('origin_type', 40)->index('ss_origin_type_idx'); // production_ncr, mes_process, remnant_scrap, stock_adjustment
                $table->unsignedBigInteger('origin_id')->nullable();
                $table->string('origin_reference', 120)->nullable();
                $table->unsignedBigInteger('source_production_order_id')->nullable()->index('ss_po_idx');
                $table->unsignedBigInteger('source_warehouse_id')->nullable();
                $table->decimal('initial_qty', 15, 4);
                $table->decimal('disposed_qty', 15, 4)->default(0);
                $table->decimal('remaining_qty', 15, 4);
                $table->decimal('unit_cost', 15, 4)->default(0);
                $table->string('reason', 255)->nullable();
                $table->string('status', 30)->default('pending_disposal')->index('ss_status_idx'); // pending_disposal, partially_disposed, disposed
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamp('recorded_at')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'scrap_code'], 'ss_tenant_code_uq');
                $table->index(['tenant_id', 'origin_type', 'origin_id'], 'ss_origin_lookup_idx');
            });
        }

        if (!Schema::hasTable('scrap_disposals')) {
            Schema::create('scrap_disposals', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('sd_tenant_idx');
                $table->unsignedBigInteger('company_id')->nullable()->index('sd_company_idx');
                $table->unsignedBigInteger('branch_id')->nullable()->index('sd_branch_idx');
                $table->string('disposal_number', 60);
                $table->string('mode', 20)->index('sd_mode_idx'); // sold | disposed
                $table->unsignedBigInteger('customer_id')->nullable()->index('sd_customer_idx');
                $table->date('disposal_date');
                $table->date('due_date')->nullable();
                $table->string('payment_terms', 100)->nullable();
                $table->string('reason', 255)->nullable();
                $table->string('witnessed_by', 150)->nullable();
                $table->string('gate_pass_no', 100)->nullable();
                $table->string('vehicle_no', 100)->nullable();
                $table->string('tax_type', 30)->default('without_tax'); // item_wise_tax | without_tax
                $table->string('gst_type', 20)->default('cgst_sgst');   // cgst_sgst | igst
                $table->unsignedBigInteger('sales_invoice_id')->nullable()->index('sd_inv_idx');
                $table->decimal('total_qty', 15, 4)->default(0);
                $table->decimal('total_cost', 15, 4)->default(0);
                $table->decimal('subtotal', 15, 4)->default(0);
                $table->decimal('tax_amount', 15, 4)->default(0);
                $table->decimal('total_recovered', 15, 4)->default(0);
                $table->decimal('net_loss', 15, 4)->default(0);
                $table->text('notes')->nullable();
                $table->string('status', 30)->default('completed');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'disposal_number'], 'sd_tenant_num_uq');
            });
        }

        if (!Schema::hasTable('scrap_disposal_lines')) {
            Schema::create('scrap_disposal_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('sdl_tenant_idx');
                $table->unsignedBigInteger('scrap_disposal_id');
                $table->unsignedBigInteger('product_id')->index('sdl_product_idx');
                $table->unsignedBigInteger('uom_id')->nullable();
                $table->decimal('quantity', 15, 4);
                $table->decimal('unit_price', 15, 4)->default(0);
                $table->decimal('tax_rate', 8, 4)->default(0);
                $table->decimal('tax_amount', 15, 4)->default(0);
                $table->decimal('subtotal', 15, 4)->default(0);
                $table->decimal('total_amount', 15, 4)->default(0);
                $table->decimal('estimated_cost', 15, 4)->default(0);
                $table->timestamps();

                $table->foreign('scrap_disposal_id', 'sdl_dsp_fk')
                    ->references('id')->on('scrap_disposals')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('scrap_disposal_allocations')) {
            Schema::create('scrap_disposal_allocations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index('sda_tenant_idx');
                $table->unsignedBigInteger('scrap_disposal_id');
                $table->unsignedBigInteger('scrap_disposal_line_id');
                $table->unsignedBigInteger('scrap_stock_id');
                $table->decimal('quantity', 15, 4);
                $table->decimal('unit_cost', 15, 4)->default(0);
                $table->decimal('allocated_cost', 15, 4)->default(0);
                $table->decimal('allocated_recovery', 15, 4)->default(0);
                $table->decimal('net_loss', 15, 4)->default(0);
                $table->timestamps();

                $table->foreign('scrap_disposal_id', 'sda_dsp_fk')
                    ->references('id')->on('scrap_disposals')->onDelete('cascade');
                $table->foreign('scrap_disposal_line_id', 'sda_line_fk')
                    ->references('id')->on('scrap_disposal_lines')->onDelete('cascade');
                $table->foreign('scrap_stock_id', 'sda_stk_fk')
                    ->references('id')->on('scrap_stocks')->onDelete('restrict');
            });
        }

        if (Schema::hasTable('invoices') && !Schema::hasColumn('invoices', 'source_type')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->string('source_type', 40)->nullable()->after('material_requirement_id')->index('inv_source_type_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'source_type')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropIndex('inv_source_type_idx');
                $table->dropColumn('source_type');
            });
        }

        Schema::dropIfExists('scrap_disposal_allocations');
        Schema::dropIfExists('scrap_disposal_lines');
        Schema::dropIfExists('scrap_disposals');
        Schema::dropIfExists('scrap_stocks');
    }
};
