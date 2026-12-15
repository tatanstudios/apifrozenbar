<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «pos.venta_rapida»: muestra el botón Venta rápida (tablet, menú web y mapa de mesas).
     * Lo reciben los roles que ya venden (pos.vender), menos el mesero, que atiende por mesas.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'pos.venta_rapida', 'guard_name' => 'api'],
            ['description' => 'Ver el botón Venta rápida (mostrador)'],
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
        Permission::where('name', 'pos.venta_rapida')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
