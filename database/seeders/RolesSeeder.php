<?php

namespace Database\Seeders;

use App\Support\CrmPermissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::transaction(function (): void {
            foreach (CrmPermissions::all() as $permission) {
                Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            }
            // The catalog grants public reference management and calendar overrides only to admin.
            foreach (CrmPermissions::ROLES as $name) {
                $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
                $granted = CrmPermissions::forRole($name);
                // Reconcile only permissions owned by this catalog; preserve unrelated grants.
                foreach (array_diff(CrmPermissions::all(), $granted) as $permission) {
                    $role->revokePermissionTo($permission);
                }
                $role->givePermissionTo($granted);
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        // User-role assignments are deliberately never changed here.
    }
}
