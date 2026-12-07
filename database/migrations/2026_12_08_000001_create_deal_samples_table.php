<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Samples sent to a customer while a deal is open (VCI demo, PDF 4.1: a free 2 kg pitch sample with a CoA).
 * A sample belongs to a deal, never to a bare lead: asking for a sample turns the lead into a deal first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deal_samples')) {
            return;
        }

        Schema::create('deal_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('crm_deal_id')->constrained('crm_deals')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->decimal('quantity', 14, 4);
            $table->foreignId('uom_id')->nullable()->constrained('uoms')->nullOnDelete();
            $table->boolean('requires_coa')->default(false); // certificate of analysis to go with the sample
            $table->string('status', 30)->default('Requested');
            $table->date('requested_on');
            $table->text('notes')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'crm_deal_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deal_samples');
    }
};
