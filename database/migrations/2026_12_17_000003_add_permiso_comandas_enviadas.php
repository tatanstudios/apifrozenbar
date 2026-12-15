<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «pos.comandas_enviadas»: muestra el botón Comandas enviadas en el menú de la tablet.
     * Lo reciben los roles que ya venden (pos.vender), menos el mesero.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'pos.comandas_enviadas', 'guard_name' => 'api'],
            ['description' => 'Ver el botón Comandas enviadas en el menú de la tablet'],
        );

        Role::where('guard_name', 'api')
            ->whereNotIn('name', ['admin', 'mesero'])
            ->whereHas('permissions', fn ($q) => $q->where('name', 'pos.vender'))
            ->get()
            ->each(fn (Role $rol) => $rol->givePermissionTo($permiso));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'pos.comandas_enviadas')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
