<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rooms')) {
            Schema::table('rooms', function (Blueprint $table) {
                $table->enum('status', ['available', 'occupied', 'under_maintenance', 'archived'])->default('available')->change();
            });
        }
        foreach (['advance_payment_transactions', 'security_deposit_transactions'] as $tableName) {
            if (! Schema::hasTable($tableName)) continue;
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (! Schema::hasColumn($tableName, 'method')) $table->enum('method', ['cash', 'gcash', 'bank_transfer'])->nullable()->after('amount');
                if (! Schema::hasColumn($tableName, 'reference_number')) $table->string('reference_number', 120)->nullable()->after('method');
            });
        }
    }

    public function down(): void
    {
        // These values and transaction details are retained as financial history.
    }
};
