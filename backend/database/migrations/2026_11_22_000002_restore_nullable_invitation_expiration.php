<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('tenant_invitations') && Schema::hasColumn('tenant_invitations', 'expires_at')) {
            Schema::table('tenant_invitations', function (Blueprint $table) {
                $table->timestamp('expires_at')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Expiration is no longer a requirement. Keep the nullable column on rollback
        // so existing invitation rows and no-expiry behavior remain safe.
    }
};
