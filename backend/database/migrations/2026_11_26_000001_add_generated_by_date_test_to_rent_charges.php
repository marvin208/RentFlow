<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('rent_charges') && ! Schema::hasColumn('rent_charges', 'generated_by_date_test')) {
            Schema::table('rent_charges', function (Blueprint $table) {
                $table->boolean('generated_by_date_test')->nullable()->after('status');
            });
        }
    }

    public function down(): void
    {
        // Keep this migration additive; test-date provenance is retained on rollback.
    }
};
