<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('advance_usage_requests') && ! Schema::hasIndex('advance_usage_requests', 'aur_advance_fk_idx')) {
            Schema::table('advance_usage_requests', fn (Blueprint $table) => $table->index('advance_payment_id', 'aur_advance_fk_idx'));
        }
        if (Schema::hasTable('advance_usage_requests') && ! Schema::hasIndex('advance_usage_requests', 'aur_charge_fk_idx')) {
            Schema::table('advance_usage_requests', fn (Blueprint $table) => $table->index('rent_charge_id', 'aur_charge_fk_idx'));
        }
        if (Schema::hasTable('advance_usage_requests') && Schema::hasIndex('advance_usage_requests', 'advance_usage_requests_advance_payment_id_rent_charge_id_unique')) {
            Schema::table('advance_usage_requests', function (Blueprint $table) {
                $table->dropUnique('advance_usage_requests_advance_payment_id_rent_charge_id_unique');
                $table->index(['advance_payment_id', 'rent_charge_id'], 'aur_advance_charge_idx');
            });
        }
    }

    public function down(): void
    {
        // Keep request attempts and their audit history; no automatic constraint rollback.
    }
};
