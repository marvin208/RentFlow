<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permission_catalog')->insertOrIgnore([
            'permission_name' => 'announcements.publish.global',
            'description' => 'Publish global announcements',
            'default_roles' => json_encode(['administrator']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Permission catalog entries are retained by additive-only migrations.
    }
};
