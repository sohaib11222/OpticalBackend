<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Procurement was introduced after the original Admin workspace permission
     * migration.  Keep System Admin's explicit, tenant-scoped grants in sync
     * without changing any shop role or broadening normal user access.
     */
    public function up(): void
    {
        $admin = Role::where('name', 'system_admin')->first();
        if (! $admin) return;

        foreach (['suppliers.read', 'suppliers.write', 'procurement.read', 'procurement.write'] as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
            $adminPermission = Permission::firstOrCreate(['name' => 'shops.'.$permission]);
            $admin->permissions()->syncWithoutDetaching([$adminPermission->id]);
        }
    }

    public function down(): void
    {
        $admin = Role::where('name', 'system_admin')->first();
        if (! $admin) return;

        $ids = Permission::whereIn('name', [
            'shops.suppliers.read', 'shops.suppliers.write',
            'shops.procurement.read', 'shops.procurement.write',
        ])->pluck('id');
        $admin->permissions()->detach($ids);
    }
};
