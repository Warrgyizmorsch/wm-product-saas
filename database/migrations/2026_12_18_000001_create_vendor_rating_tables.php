<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor rating scorecard (VCI PDF 5.1, PUR-03): one rating per vendor and month, a simple vendor CAPA record raised
 * when the grade is below A, and the checklist of documents that came with each tanker (weighbridge ticket).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('vendor_ratings')) {
            Schema::create('vendor_ratings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('vendor_id')->index();
                $table->date('period_month');                       // first day of the rated month

                // What the scores were worked out from
                $table->decimal('received_qty', 14, 4)->default(0);
                $table->decimal('accepted_qty', 14, 4)->default(0);
                $table->unsignedInteger('deliveries')->default(0);
                $table->unsignedInteger('deliveries_on_time')->default(0);
                $table->unsignedInteger('rejected_deliveries')->default(0);
                $table->unsignedInteger('documents_required')->default(0);
                $table->unsignedInteger('documents_received')->default(0);

                // Points. A part with no data in the month is null ("n/a") and left out of the total.
                $table->decimal('quality_score', 8, 4)->nullable();
                $table->decimal('delivery_score', 8, 4)->nullable();
                $table->decimal('price_score', 8, 4)->nullable();
                $table->decimal('documents_score', 8, 4)->nullable();
                $table->decimal('total_score', 8, 4)->default(0);
                $table->string('grade', 1)->default('C');

                $table->json('details')->nullable();                 // deliveries, price lines, rejection causes
                $table->dateTime('calculated_at')->nullable();
                $table->unsignedBigInteger('calculated_by')->nullable(); // null = the monthly automatic run
                $table->timestamps();

                $table->unique(['tenant_id', 'vendor_id', 'period_month'], 'vendor_ratings_unique');
            });
        }

        if (!Schema::hasTable('vendor_capas')) {
            Schema::create('vendor_capas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('capa_number', 30);
                $table->unsignedBigInteger('vendor_id')->index();
                $table->unsignedBigInteger('vendor_rating_id')->nullable()->index();
                $table->date('period_month');
                $table->decimal('score', 8, 4)->default(0);
                $table->string('grade', 1)->default('C');
                $table->text('reason');                              // made from the weak parts of the rating
                $table->text('root_cause')->nullable();
                $table->text('corrective_action')->nullable();
                $table->text('preventive_action')->nullable();
                $table->unsignedBigInteger('owner_id')->nullable();
                $table->date('target_date')->nullable();
                $table->string('status', 10)->default('open');       // open | closed
                $table->text('closing_remarks')->nullable();
                $table->dateTime('closed_at')->nullable();
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'capa_number']);
                $table->unique(['tenant_id', 'vendor_id', 'period_month'], 'vendor_capas_unique');
            });
        }

        if (Schema::hasTable('weighbridge_tickets') && !Schema::hasColumn('weighbridge_tickets', 'documents_received')) {
            Schema::table('weighbridge_tickets', function (Blueprint $table) {
                // {"invoice": true, "challan": true, "eway": true, "certificate": false, "lr": true}; null = not checked
                $table->json('documents_received')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('weighbridge_tickets', 'documents_received')) {
            Schema::table('weighbridge_tickets', function (Blueprint $table) {
                $table->dropColumn('documents_received');
            });
        }
        Schema::dropIfExists('vendor_capas');
        Schema::dropIfExists('vendor_ratings');
    }
};
