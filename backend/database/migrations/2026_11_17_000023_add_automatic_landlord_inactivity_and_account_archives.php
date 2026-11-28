<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('status', ['active', 'inactive', 'inactive_warning', 'deactivated'])->default('active')->change();
            if (! Schema::hasColumn('users', 'deleted_at')) $table->timestamp('deleted_at')->nullable()->index();
        });
        if (Schema::hasTable('advance_payment_allocations') && Schema::hasColumn('advance_payment_allocations', 'rent_charge_id')) {
            Schema::table('advance_payment_allocations', function (Blueprint $table) {
                $table->foreignId('rent_charge_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Status and archive history are kept to avoid losing account state.
    }
};
