<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('production_operator_skills');
    }

    public function down(): void
    {
        // Intentionally left empty: Operator Skills & Certifications feature was removed.
    }
};
