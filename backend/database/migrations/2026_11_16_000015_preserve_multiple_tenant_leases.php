<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('leases', function (Blueprint $table) {
            $table->dropUnique('leases_tenant_user_id_unique');
        });
    }

    public function down(): void
    {
        // Historical rentals must remain distinct; this constraint is intentionally not restored.
    }
};
