<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('tenant_invitations') && ! Schema::hasColumn('tenant_invitations', 'code_encrypted')) {
            Schema::table('tenant_invitations', function (Blueprint $table) {
                $table->text('code_encrypted')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Keep issued invitation data intact on rollback.
    }
};
