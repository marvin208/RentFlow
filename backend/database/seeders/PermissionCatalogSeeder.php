<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PermissionCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            'admin.dashboard' => ['View administrator dashboard', ['administrator']],
            'users.view' => ['View user directory and account details', ['administrator']],
            'users.manage' => ['Edit accounts, reset passwords, and change account status', ['administrator']],
            'permissions.manage' => ['Manage application permissions by role', ['administrator']],
            'audit.view' => ['View and search activity logs', ['administrator']],
            'properties.view.any' => ['View all properties', ['administrator']],
            'properties.manage.any' => ['Manage any property', ['administrator']],
            'payments.view.any' => ['View system-wide payment records', []],
            'reports.system' => ['View system-wide reports', []],
            'announcements.publish.global' => ['Publish global announcements', ['administrator']],
            'settings.manage' => ['Manage system settings', ['administrator']],
            'landlord.dashboard' => ['View landlord dashboard', ['landlord']],
            'landlord.rooms' => ['Manage rooms', ['landlord']],
            'landlord.tenants' => ['Manage tenants and rentals', ['landlord']],
            'landlord.requirements' => ['Review tenant requirements', ['landlord']],
            'landlord.payments' => ['Manage landlord payment records', ['landlord']],
            'landlord.announcements' => ['Manage landlord announcements', ['landlord']],
            'landlord.calendar' => ['Manage landlord calendar', ['landlord']],
            'landlord.reports' => ['View landlord records and reports', ['landlord']],
            'landlord.trash' => ['Manage archived landlord records', ['landlord']],
            'landlord.concerns' => ['Respond to tenant concerns', ['landlord']],
            'tenant.dashboard' => ['View tenant dashboard', ['tenant']],
            'tenant.rental' => ['View rental and charges', ['tenant']],
            'tenant.payments' => ['Submit and view payments', ['tenant']],
            'tenant.advance' => ['View and request advance use', ['tenant']],
            'tenant.security_deposit' => ['View security deposit information', ['tenant']],
            'tenant.requirements' => ['Submit tenant requirements', ['tenant']],
            'tenant.announcements' => ['View tenant announcements', ['tenant']],
            'tenant.concerns' => ['Submit tenant concerns', ['tenant']],
            'payment.receipts.view' => ['View own or landlord-owned payment receipts', ['landlord', 'tenant']],
            'profile.manage' => ['View and update own profile', ['administrator', 'landlord', 'tenant']],
            'notifications.view' => ['View own notifications', ['administrator', 'landlord', 'tenant']],
        ];
        foreach ($permissions as $key => [$description, $roles]) {
            $values = [
                'description' => $description,
                'default_roles' => json_encode($roles),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($key === 'announcements.publish.global') {
                DB::table('permission_catalog')->insertOrIgnore(['permission_name' => $key] + $values);
                continue;
            }
            DB::table('permission_catalog')->updateOrInsert(
                ['permission_name' => $key],
                $values
            );
        }
    }
}
