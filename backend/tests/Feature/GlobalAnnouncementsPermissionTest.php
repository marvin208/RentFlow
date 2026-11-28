<?php

namespace Tests\Feature;

use Database\Seeders\PermissionCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GlobalAnnouncementsPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_migration_and_seeder_are_idempotent_without_overwriting_existing_values(): void
    {
        $count = DB::table('permission_catalog')->count();
        DB::table('permission_catalog')
            ->where('permission_name', 'announcements.publish.global')
            ->update([
                'description' => 'Customized announcement permission',
                'default_roles' => json_encode(['tenant']),
            ]);

        $migration = require database_path('migrations/2026_11_24_000003_ensure_global_announcements_permission.php');
        $migration->up();
        $migration->up();
        $seeder = new PermissionCatalogSeeder();
        $seeder->run();
        $seeder->run();

        $this->assertSame($count, DB::table('permission_catalog')->count());
        $this->assertSame(1, DB::table('permission_catalog')
            ->where('permission_name', 'announcements.publish.global')
            ->count());
        $this->assertDatabaseHas('permission_catalog', [
            'permission_name' => 'announcements.publish.global',
            'description' => 'Customized announcement permission',
            'default_roles' => json_encode(['tenant']),
        ]);
    }
}
