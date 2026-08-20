<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $roles = ['super_admin', 'administrator', 'importer', 'reviewer', 'viewer'];
        foreach ($roles as $roleName) {
            Role::firstOrCreate(['name' => $roleName]);
        }

        $permissions = [
            'manage_users', 'manage_target_systems', 'configure_connections',
            'upload_excel', 'run_ai_mapping', 'approve_mapping', 'run_validation',
            'execute_import', 'update_existing_records', 'view_reports',
            'view_audit_logs', 'rollback_imports', 'manage_settings',
        ];
        foreach ($permissions as $permissionName) {
            Permission::firstOrCreate(['name' => $permissionName]);
        }

        $superAdmin = Role::findByName('super_admin');
        $superAdmin->syncPermissions($permissions);

        $admin = User::firstOrCreate(
            ['email' => 'admin@local.test'],
            ['name' => 'Admin', 'password' => bcrypt('ChangeMe123!'), 'is_active' => true]
        );
        $admin->assignRole('super_admin');
    }
}
