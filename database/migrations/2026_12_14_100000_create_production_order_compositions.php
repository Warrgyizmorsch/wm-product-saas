<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-01 — one-time composition for a production order. Every version of the composition (v1, v2 ... after a rejection + Revise) is kept
 * with its lines; the order carries a flag + the version in force. The order status "composition_pending" (a plain string) sits before draft.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_order_compositions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('production_order_id')->index();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('entry_mode', 12)->default('manual'); // percentage | manual
            $table->decimal('quantity', 15, 4)->default(0);       // quantity to produce, as asked in this version
            $table->text('reason');
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->unique(['production_order_id', 'version'], 'po_comp_order_version_unique');
        });

        Schema::create('production_order_composition_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('composition_id')->index();
            $table->unsignedBigInteger('material_id');
            $table->unsignedBigInteger('uom_id')->nullable();
            $table->decimal('percentage', 9, 4)->nullable();   // percentage mode only
            $table->decimal('quantity', 15, 4)->default(0);   // planned quantity in the product's own unit (bags, kg ...)
            $table->decimal('weight_kg', 15, 4)->default(0);  // the same quantity in kg
            $table->timestamps();
        });

        Schema::table('production_orders', function (Blueprint $table) {
            $table->boolean('has_custom_composition')->default(false)->after('type');
            $table->unsignedBigInteger('current_composition_id')->nullable()->after('has_custom_composition');
        });
    }

    public function down(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropColumn(['has_custom_composition', 'current_composition_id']);
        });
        Schema::dropIfExists('production_order_composition_items');
        Schema::dropIfExists('production_order_compositions');
    }
};
