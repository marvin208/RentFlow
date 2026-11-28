<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'must_change_password')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('must_change_password')->default(false);
            });
        }

        if (! Schema::hasColumn('admin_profiles', 'contact_number')) {
            Schema::table('admin_profiles', function (Blueprint $table) {
                $table->string('contact_number', 30)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Account management fields are intentionally retained by additive-only migrations.
    }
};
