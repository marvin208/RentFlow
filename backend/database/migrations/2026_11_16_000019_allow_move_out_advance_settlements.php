<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('advance_payment_allocations')) {
            if (Schema::hasColumn('advance_payment_allocations', 'advance_usage_request_id')) {
                Schema::table('advance_payment_allocations', fn (Blueprint $table) => $table->foreignId('advance_usage_request_id')->nullable()->change());
            }
            if (! Schema::hasColumn('advance_payment_allocations', 'settlement_record_id')) {
                Schema::table('advance_payment_allocations', fn (Blueprint $table) => $table->foreignId('settlement_record_id')->nullable()->after('advance_usage_request_id')->constrained('move_in_out_records')->restrictOnDelete());
            }
        }
    }

    public function down(): void
    {
        // Keep financial settlement references; no automatic rollback drops historical columns.
    }
};
