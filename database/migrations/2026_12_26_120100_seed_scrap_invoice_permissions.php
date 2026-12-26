<?php

use App\Models\Access\Permission;
use App\Models\Access\Role;
use App\Models\Access\RolePermission;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** permission name => [description, roles granted at tenant scope] */
    private const PERMISSIONS = [
        'sales.scrap_invoices.view' => [
            'View scrap sale invoices regardless of CRM account ownership',
            ['tenant_owner', 'company_admin', 'sales_manager', 'inventory_manager'],
        ],
        'sales.scrap_invoices.manage' => [
            'Create and manage scrap disposals, write-off memos, and scrap sale invoices',
            ['tenant_owner', 'company_admin', 'inventory_manager'],
        ],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name => [$description, $roleSlugs]) {
            [$module, $entity, $action] = explode('.', $name);

            $permission = Permission::firstOrCreate(
                ['name' => $name],
                [
                    'module' => $module,
                    'entity' => $entity,
                    'action' => $action,
                    'description' => $description,
                    'is_system' => true,
                ]
            );

            foreach (Role::whereIn('slug', ['super_admin'])->get() as $role) {
                RolePermission::firstOrCreate([
                    'role_id' => $role->id,
                    'permission_id' => $permission->id,
                    'scope' => RolePermission::SCOPE_PLATFORM,
                ]);
            }

            foreach (Role::whereIn('slug', $roleSlugs)->get() as $role) {
                RolePermission::firstOrCreate([
                    'role_id' => $role->id,
                    'permission_id' => $permission->id,
                    'scope' => RolePermission::SCOPE_TENANT,
                ]);
            }
        }
    }

    public function down(): void
    {
        $ids = Permission::whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        RolePermission::whereIn('permission_id', $ids)->delete();
        Permission::whereIn('id', $ids)->delete();
    }
};
