<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('production_scrap_disposals');
    }

    public function down(): void
    {
        // Legacy table replaced by scrap_stocks / scrap_disposals.
    }
};
