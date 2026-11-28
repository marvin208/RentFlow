<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->nullable()->unique()->after('name');
            $table->string('email')->nullable()->change();
            $table->enum('role', ['administrator', 'landlord', 'tenant'])->default('tenant')->after('password');
            $table->enum('status', ['active', 'inactive', 'deactivated'])->default('active')->after('role');
            $table->timestamp('last_login_at')->nullable()->after('status');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_username_or_email_required CHECK (NULLIF(TRIM(username), '') IS NOT NULL OR NULLIF(TRIM(email), '') IS NOT NULL)");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE users DROP CHECK users_username_or_email_required');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_username_unique');
            $table->dropColumn(['username', 'role', 'status', 'last_login_at']);
            $table->string('email')->nullable(false)->change();
        });
    }
};
